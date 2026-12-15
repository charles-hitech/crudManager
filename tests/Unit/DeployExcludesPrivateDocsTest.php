<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Keeps the secret-handling notes off the server: they live in docs-private/, which the deploy upload skips. */
class DeployExcludesPrivateDocsTest extends TestCase
{
    private function root(string $path = ''): string
    {
        return dirname(__DIR__, 2).($path === '' ? '' : DIRECTORY_SEPARATOR.$path);
    }

    public function test_the_deploy_upload_excludes_the_private_docs_folder(): void
    {
        $workflow = (string) file_get_contents($this->root('.github/workflows/deploy-staging.yml'));

        $this->assertStringContainsString("--exclude='./docs-private'", $workflow);
        $this->assertFileExists($this->root('docs-private/ENV-ENCRYPTION.md'));
    }

    public function test_even_the_private_doc_keeps_the_exact_key_path_out_of_git(): void
    {
        $text = (string) file_get_contents($this->root('docs-private/ENV-ENCRYPTION.md'));

        foreach (['config/runtime', 'laravel-keys', '.env.key'] as $needle) {
            $this->assertStringNotContainsString($needle, $text, "the doc must point to the password manager instead of naming $needle");
        }
    }

    public function test_deployed_docs_do_not_say_where_the_secrets_are(): void
    {
        foreach (['README.md', '.env.example'] as $file) {
            $text = (string) file_get_contents($this->root($file));

            foreach (['config/runtime', 'APP_ENV_SEED', 'laravel-keys', '.env.key'] as $needle) {
                $this->assertStringNotContainsStringIgnoringCase($needle, $text, "$file must not mention $needle");
            }
        }
    }
}
