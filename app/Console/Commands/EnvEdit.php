<?php

namespace App\Console\Commands;

use App\Support\EncryptedEnv;
use App\Support\EnvEditor;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

/**
 * Edit an encrypted env file in one step: decrypt to a private temp file, open an editor, validate, show which
 * variable NAMES changed, re-encrypt with the same key, wipe the temp file. Values are never printed.
 */
class EnvEdit extends Command
{
    protected $signature = 'env:edit
        {--name=staging : Edits .env.{name}.encrypted (ignored when --file is given)}
        {--file= : Path of the encrypted file (default: .env.{name}.encrypted, else .env.encrypted)}
        {--key= : Decryption key (local: default is the stored one, else asked; for the installed server copy it must be typed: --key or the prompt)}
        {--editor= : Editor command (default: $EDITOR, then nano / notepad; for VS Code use "code --wait")}
        {--allow-app-key-change : Allow APP_KEY to change (existing encrypted database columns become unreadable)}';

    protected $description = 'Add, change or remove values in the encrypted env file (decrypt, edit, re-encrypt, wipe)';

    public function handle(): int
    {
        $file = $this->resolveFile();
        if ($file === null) {
            $this->error('No encrypted env file found. Pass --file=..., or --name=<name> for .env.<name>.encrypted.');

            return self::FAILURE;
        }

        $key = $this->resolveKey($file);
        if ($key === '') {
            if (! EnvEditor::isServerCopy($file)) {
                $this->error('No key given.');
            }

            return self::FAILURE;
        }

        try {
            $original = EnvEditor::decrypt((string) file_get_contents($file), $key);
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $tmp = tempnam(sys_get_temp_dir(), 'envedit_'); // created with mode 600
        if ($tmp === false) {
            $this->error('Could not create a private temporary file.');

            return self::FAILURE;
        }

        try {
            chmod($tmp, 0600);
            file_put_contents($tmp, $original);

            $edited = $this->editLoop($tmp);
            if ($edited === null) {
                $this->warn('Aborted. The encrypted file was not changed.');

                return self::FAILURE;
            }

            $diff = EnvEditor::diffNames($original, $edited);
            if (! $diff['added'] && ! $diff['removed'] && ! $diff['changed']) {
                $this->info('No changes. The encrypted file was not touched.');

                return self::SUCCESS;
            }

            $this->line('Changes (names only):');
            foreach (['added' => '+', 'removed' => '-', 'changed' => '~'] as $kind => $sign) {
                foreach ($diff[$kind] as $name) {
                    $this->line("  $sign $name  ($kind)");
                }
            }

            if (in_array('APP_KEY', array_merge($diff['changed'], $diff['removed']), true) && ! $this->option('allow-app-key-change')) {
                $this->error('APP_KEY changed. Encrypted database columns would become unreadable. Move the old key to APP_PREVIOUS_KEYS, or re-run with --allow-app-key-change if you are sure.');

                return self::FAILURE;
            }

            if (! $this->confirm('Save these changes?', true)) {
                $this->warn('Aborted. The encrypted file was not changed.');

                return self::FAILURE;
            }

            $this->writeAtomically($file, EnvEditor::encrypt($edited, $key));
        } finally {
            $this->wipe($tmp);
        }

        $this->info('Saved '.basename($file).' (same key, plain copy wiped).');

        if (EnvEditor::isServerCopy($file)) {
            $this->call('queue:restart'); // server copy: running workers pick up the new values
            $this->line('Server copy updated. Make the SAME change in Git (.env.<name>.encrypted, edited locally) or the next deploy overwrites it.');
        } else {
            $this->line('Next: git add '.basename($file).' && git commit && git push');
        }

        return self::SUCCESS;
    }

    private function resolveFile(): ?string
    {
        if ($given = $this->option('file')) {
            return is_file($given) ? $given : null;
        }

        foreach (['.env.'.$this->option('name').'.encrypted', EncryptedEnv::FILE] as $name) {
            if (is_file(base_path($name))) {
                return base_path($name);
            }
        }

        return null;
    }

    /**
     * Local (Git copy): --key, else the stored key, else asked. Installed server copy: the stored key is NOT used;
     * the key has to be typed (--key or the hidden prompt), so editing there is a deliberate act.
     */
    private function resolveKey(string $file): string
    {
        if (EnvEditor::isServerCopy($file)) {
            $key = trim((string) $this->option('key'));
            if ($key === '' && $this->input->isInteractive()) {
                $key = trim((string) $this->secret('Decryption key (base64:...)'));
            }
            if ($key === '') {
                $this->error('On the server the key must be typed (--key or the prompt); the stored key is not used here.');
            }

            return $key;
        }

        $key = (string) ($this->option('key') ?: EncryptedEnv::findKey(base_path()) ?: '');

        return trim($key !== '' ? $key : (string) $this->secret('Decryption key (base64:...)'));
    }

    /** Opens the editor until the text is a valid env file. Returns the new text, or null when the user gives up. */
    private function editLoop(string $tmp): ?string
    {
        while (true) {
            $this->runEditor($tmp);
            $text = (string) file_get_contents($tmp);

            if (($error = EnvEditor::validate($text)) === null) {
                return $text;
            }

            $this->error($error);
            if (! $this->confirm('Edit again?', true)) {
                return null;
            }
        }
    }

    private function runEditor(string $tmp): void
    {
        $editor = $this->option('editor') ?: getenv('EDITOR') ?: getenv('VISUAL')
            ?: (DIRECTORY_SEPARATOR === '\\' ? 'notepad' : 'nano');

        $process = Process::fromShellCommandline($editor.' '.escapeshellarg($tmp));
        $process->setTimeout(null);
        if (Process::isTtySupported()) {
            $process->setTty(true);
        }
        $process->run();
    }

    private function writeAtomically(string $file, string $payload): void
    {
        $part = $file.'.tmp'.bin2hex(random_bytes(3));
        file_put_contents($part, $payload);
        if (! @rename($part, $file)) {
            @unlink($part);
            throw new \RuntimeException('Could not write '.$file);
        }
    }

    private function wipe(string $path): void
    {
        if (is_file($path)) {
            @file_put_contents($path, random_bytes(max(1, (int) filesize($path))));
            @unlink($path);
        }
    }
}
