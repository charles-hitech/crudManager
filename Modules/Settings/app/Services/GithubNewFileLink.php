<?php

namespace Modules\Settings\Services;

/**
 * Builds a GitHub "new file" link with the file name and content already filled in:
 * https://github.com/<owner>/<repo>/new/<branch>?filename=<path>&value=<content>
 * Pure string work: it never talks to GitHub, so no token is needed. The person who opens the link commits it
 * with their own GitHub login.
 */
final class GithubNewFileLink
{
    /** Longer URLs may be cut by the browser or GitHub: the UI then offers "copy file content" only. */
    public const MAX_URL_LENGTH = 7000;

    /**
     * @return array{url:string,path:string,too_long:bool}
     *
     * @throws \InvalidArgumentException on a repo, branch or path that is not plain
     */
    public static function make(string $repo, string $branch, string $path, string $content): array
    {
        if (! preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo)) {
            throw new \InvalidArgumentException('Invalid GitHub repository.');
        }
        if (! preg_match('#^[A-Za-z0-9._/-]+$#', $branch) || str_contains($branch, '..') || str_starts_with($branch, '/') || str_ends_with($branch, '/')) {
            throw new \InvalidArgumentException('Invalid branch name.');
        }
        if (! preg_match('#^[A-Za-z0-9_./-]+$#', $path) || str_contains($path, '..') || str_starts_with($path, '/')) {
            throw new \InvalidArgumentException('Invalid file path.');
        }

        // Branch slashes stay as path separators (feature/x); everything else is percent-encoded.
        $branchPart = implode('/', array_map('rawurlencode', explode('/', $branch)));
        $url = 'https://github.com/'.$repo.'/new/'.$branchPart
            .'?filename='.rawurlencode($path).'&value='.rawurlencode($content);

        return ['url' => $url, 'path' => $path, 'too_long' => strlen($url) > self::MAX_URL_LENGTH];
    }
}
