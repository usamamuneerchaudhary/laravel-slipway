<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Security;

use RuntimeException;

/**
 * Lightweight credential detection.
 *
 * It catches the obvious, high-confidence leaks (cloud keys, tokens, private keys, webhook URLs,
 * committed .env files) without any external download. It is a first line of defence, not a
 * replacement for dedicated tooling such as gitleaks or GitHub secret scanning.
 *
 * Findings never include the matched value. A line containing "slipway-scan-ignore" is skipped.
 */
final class SecretScanner
{
    private const array PATTERNS = [
        'AWS access key ID' => '/\b(?:AKIA|ASIA)[0-9A-Z]{16}\b/',
        'GitHub token' => '/\bgh[pousr]_[A-Za-z0-9]{36,}\b/',
        'GitHub fine-grained token' => '/\bgithub_pat_[A-Za-z0-9_]{50,}\b/',
        'GitLab token' => '/\bglpat-[A-Za-z0-9_\-]{20,}\b/',
        'Slack token' => '/\bxox[baprs]-[A-Za-z0-9-]{10,}\b/',
        'Slack webhook URL' => '#https://hooks\.slack\.com/(?:services|workflows)/[A-Za-z0-9/_-]{20,}#',
        'Teams webhook URL' => '#https://[A-Za-z0-9.-]+\.(?:webhook\.office\.com|logic\.azure\.com)/[A-Za-z0-9/@._?=&%-]{20,}#',
        'Private key' => '/-----BEGIN (?:RSA |EC |DSA |OPENSSH |PGP |ENCRYPTED )?PRIVATE KEY(?: BLOCK)?-----/',
        'Stripe live key' => '/\b[sr]k_live_[0-9a-zA-Z]{24,}\b/',
        'Google API key' => '/\bAIza[0-9A-Za-z_\-]{35}\b/',
        'npm token' => '/\bnpm_[A-Za-z0-9]{36}\b/',
    ];

    private const string SENSITIVE_NAME = '/(?:PASSWORD|PASSWD|SECRET|TOKEN|PRIVATE_KEY|API_KEY|ACCESS_KEY|CREDENTIALS?)$/i';

    /**
     * Assignments that are only searched for in files. In a pipeline they are ordinary: a workflow may set a
     * throwaway APP_KEY, or a connection URL for the service container it starts.
     */
    private const array FILE_PATTERNS = [
        'AWS secret access key' => '/\b(?:aws_?)?secret_?access_?key\b["\']?\s*(?:=>|=|:)\s*["\']?(?![A-Za-z0-9\/+]*EXAMPLE)[A-Za-z0-9\/+]{40}(?![A-Za-z0-9\/+=])/i',
        'Password in a connection URL' => '#\b(?:mysql|mariadb|pgsql|postgres(?:ql)?|mongodb(?:\+srv)?|rediss?|amqps?)://'
            . '[^\s:/@"\']*:(?![$<{%*\[]|(?:your|my|some)?[_-]?(?:db)?[_-]?(?:pass|password|secret|changeme|example)\b)[^\s:/@"\']{6,}'
            . '@(?!127\.|0\.0\.0\.0|(?:[\w-]+\.)*example\.|(?:[\w-]+\.)+(?:test|local|localhost|invalid)\b)[\w-]+(?:\.[\w-]+)+#i',
    ];

    private const string APP_KEY_PATTERN = '/^\s*(?:-\s*|export\s+)?["\']?APP_KEY=["\']?base64:[A-Za-z0-9+\/]{43}=/m';

    /** Where a committed APP_KEY is a throwaway one. */
    private const string APP_KEY_ALLOWED = '#(?:^|/)(?:tests|\.github)/|(?:^|/)\.env\.(?:testing|ci|dusk[^/]*|[^/]*example)$#';

    /** Env files with real values, copies of them included, and private keys. */
    private const string COMMITTED_FILE = '/^(?:\.env(?:~|\.(?:backup|bak|old|orig|save|copy|prod|production|staging|stage|live|local)(?:[._-].+)?)?|id_(?:rsa|ed25519|ecdsa))$/';

    /** Templates, and the output of env:encrypt, which is meant to be committed. */
    private const string NOT_CREDENTIALS = '/\.(?:example|sample|template|dist|encrypted)$/';

    private const array SKIP_DIRS = ['.git', 'vendor', 'node_modules', 'storage', 'bootstrap/cache', 'public/build', 'public/hot'];

    private const array SKIP_ANYWHERE = ['.git', 'node_modules'];

    private const array BINARY_EXTENSIONS = [
        'png', 'jpg', 'jpeg', 'gif', 'webp', 'ico', 'bmp', 'avif', 'woff', 'woff2', 'ttf', 'otf', 'eot',
        'pdf', 'zip', 'gz', 'tgz', 'tar', 'mp3', 'mp4', 'mov', 'webm', 'psd', 'sketch', 'fig',
    ];

    private const int MAX_FILE_BYTES = 1_048_576;

    private int $filesScanned = 0;

    /** @var array<string,string> */
    private array $unscanned = [];

    /** What git printed when the last command failed. */
    private string $gitError = '';

    /** @param list<string> $ignorePrefixes Relative path prefixes excluded from file scans. */
    public function __construct(private readonly array $ignorePrefixes = [])
    {
    }

    /** How many files the last directory or changed-files scan actually read. */
    public function filesScanned(): int
    {
        return $this->filesScanned;
    }

    /**
     * Text files the last directory or changed-files scan left out, so a pass never hides them.
     *
     * @return array<string,string> Path => why it was not read.
     */
    public function unscannedFiles(): array
    {
        return $this->unscanned;
    }

    /** @return list<Finding> */
    public function scanString(string $text, string $location): array
    {
        return $this->search(self::PATTERNS, $text, $location);
    }

    /**
     * @param  array<string,string>  $patterns
     * @return list<Finding>
     */
    private function search(array $patterns, string $text, string $location): array
    {
        if (! $this->containsAnyPattern($patterns, $text)) {
            return [];
        }

        $findings = [];
        $lineNo = 0;

        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $lineNo++;

            if (str_contains($line, 'slipway-scan-ignore')) {
                continue;
            }

            foreach ($patterns as $type => $regex) {
                if (preg_match($regex, $line) === 1) {
                    $findings[] = new Finding($type, "{$location}:{$lineNo}");
                }
            }
        }

        return $findings;
    }

    /**
     * Fast path: nearly every file is clean, so test the whole text once per pattern before paying
     * for a line-by-line pass. No pattern can span a line break, so a miss here is a miss everywhere.
     *
     * @param  array<string,string>  $patterns
     */
    private function containsAnyPattern(array $patterns, string $text): bool
    {
        foreach ($patterns as $regex) {
            if (preg_match($regex, $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Scan a (raw or normalized) config array: every string value for credential patterns, and
     * every `env` map for sensitive-looking names carrying literal values.
     *
     * @param array<mixed> $config
     * @return list<Finding>
     */
    public function scanConfig(array $config, string $prefix = 'config'): array
    {
        $findings = [];

        foreach ($config as $key => $value) {
            $path = $prefix . '.' . $key;

            if (is_array($value)) {
                if ($key === 'env' || $key === 'variables') {
                    $findings = array_merge($findings, $this->scanEnvMap($value, $path));
                }
                $findings = array_merge($findings, $this->scanConfig($value, $path));
                continue;
            }

            if (is_string($value)) {
                $findings = array_merge($findings, $this->scanString($value, $path));
            }
        }

        return $findings;
    }

    /**
     * @param array<mixed> $env
     * @return list<Finding>
     */
    private function scanEnvMap(array $env, string $path): array
    {
        $findings = [];

        foreach ($env as $name => $value) {
            if (! is_string($name) || ! is_scalar($value) || (string) $value === '') {
                continue;
            }

            $text = (string) $value;
            $isReference = str_starts_with($text, '$') || str_contains($text, '${');

            if (preg_match(self::SENSITIVE_NAME, $name) === 1 && ! $isReference) {
                $findings[] = new Finding(
                    'Literal value for sensitive variable',
                    "{$path}.{$name}",
                    'Declare it under "secrets" and read it as $' . $name . ' in the step.'
                );
            }
        }

        return $findings;
    }

    /**
     * Walk a project directory looking for committed credentials.
     *
     * @return list<Finding>
     */
    public function scanDirectory(string $root): array
    {
        $this->filesScanned = 0;
        $this->unscanned = [];
        $root = rtrim($root, '/\\');

        $files = $this->repositoryFiles($root);
        if ($files !== null) {
            return $this->scanFiles($root, $files);
        }

        $findings = [];

        foreach (@scandir($root) ?: [] as $name) {
            if ($this->isCommittedFile($name) && is_file($root . '/' . $name) && ! $this->ignored($name)) {
                $findings[] = $this->committedFile($name);
            }
        }

        $this->walk($root, '', $findings);

        return $findings;
    }

    /**
     * Scan only the files that changed: modified, staged (as staged) and untracked (not gitignored) files, or,
     * with $base, everything that differs from that ref. Deleted files are ignored. Meant for
     * pre-commit hooks and pull request checks, where a full scan of a large repository is wasteful.
     *
     * @return list<Finding>
     * @throws RuntimeException When $root is not a git work tree, git is unavailable or cannot read it, or $base is not a valid ref.
     */
    public function scanChanged(string $root, ?string $base = null): array
    {
        $this->filesScanned = 0;
        $this->unscanned = [];
        $root = rtrim($root, '/\\');

        if ($base !== null && preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.\/@^~{}-]*$/', $base) !== 1) {
            throw new RuntimeException("[{$base}] is not a valid git ref.");
        }

        if (! file_exists($root . '/.git')) {
            throw new RuntimeException('--changed needs a git repository.');
        }

        $reference = $base ?? 'HEAD';
        $tracked = $this->git($root, ['diff', '--name-only', '--relative', '--diff-filter=ACMR', '-z', $reference, '--']);

        if ($tracked === null && $base !== null) {
            throw new RuntimeException("Could not diff against [{$base}]. Is it a valid ref in this repository?");
        }

        if ($tracked === null) {
            // Either there are no commits yet, and every non-ignored file is "new", or git cannot read
            // the repository at all. The second must not look like a clean scan.
            $files = $this->repositoryFiles($root);

            if ($files === null) {
                throw new RuntimeException('git could not read this repository, so nothing was scanned.' . ($this->gitError !== '' ? ' ' . $this->gitError : ''));
            }

            return [...$this->scanFiles($root, $files), ...$this->scanStaged($root)];
        }

        $untracked = $this->git($root, ['ls-files', '-z', '--others', '--exclude-standard']);

        if ($untracked === null) {
            throw new RuntimeException('Could not list untracked files. Is git available?');
        }

        $files = array_values(array_unique([...$this->splitPaths($tracked), ...$this->splitPaths($untracked)]));

        return [...$this->scanFiles($root, $files), ...$this->scanStaged($root)];
    }

    /**
     * Staged content that differs from the file on disk. The next commit contains what is staged, so a
     * credential that was staged and then edited out of the working copy would still be committed.
     *
     * @return list<Finding>
     */
    private function scanStaged(string $root): array
    {
        $staged = $this->git($root, ['diff', '--cached', '--name-only', '--relative', '--diff-filter=ACMR', '-z', '--']);
        $edited = $this->git($root, ['diff', '--name-only', '--relative', '-z', '--']);

        if ($staged === null || $edited === null) {
            throw new RuntimeException('git could not list the staged files.' . ($this->gitError !== '' ? ' ' . $this->gitError : ''));
        }

        $findings = [];
        foreach (array_intersect($this->splitPaths($staged), $this->splitPaths($edited)) as $rel) {
            if ($this->skippedDir($root, $rel) || $this->ignored($rel)) {
                continue;
            }

            $location = $rel . ' (staged)';
            if ($this->isCommittedFile($rel)) {
                $findings[] = $this->committedFile($location);
            }

            $contents = $this->isBinaryName($rel) ? null : $this->git($root, ['cat-file', 'blob', ':./' . $rel]);
            if ($contents !== null) {
                array_push($findings, ...$this->scanContents($contents, $rel, $location));
            }
        }

        return $findings;
    }

    private function isCommittedFile(string $path): bool
    {
        $name = basename($path);

        return preg_match(self::COMMITTED_FILE, $name) === 1 && preg_match(self::NOT_CREDENTIALS, $name) !== 1;
    }

    private function committedFile(string $location): Finding
    {
        return new Finding(
            'Committed credentials file',
            $location,
            'Remove it from the repository, add it to .gitignore, and rotate anything it contained.'
        );
    }

    /**
     * Files git considers part of the project: tracked, plus untracked files that are not
     * gitignored. A developer's local, gitignored `.env` is therefore never reported as "committed".
     *
     * @return list<string>|null Relative paths, or null when $root is not a git work tree (or git is unavailable).
     */
    private function repositoryFiles(string $root): ?array
    {
        if (! file_exists($root . '/.git')) {
            return null;
        }

        $output = $this->git($root, ['ls-files', '-z', '--cached', '--others', '--exclude-standard']);

        return $output === null ? null : $this->splitPaths($output);
    }

    /**
     * @param list<string> $arguments
     * @return string|null Standard output, or null when git is unavailable or exits non-zero.
     */
    private function git(string $root, array $arguments): ?string
    {
        if (! function_exists('proc_open')) {
            return null;
        }

        $process = @proc_open(['git', '-C', $root, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        if (! is_resource($process)) {
            return null;
        }

        $output = (string) stream_get_contents($pipes[1]);
        $error = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        if (proc_close($process) !== 0) {
            $this->gitError = trim(strtok($error, "\n") ?: '');

            return null;
        }

        return $output;
    }

    /** @return list<string> */
    private function splitPaths(string $nulSeparated): array
    {
        return array_values(array_filter(explode("\0", $nulSeparated), static fn (string $path): bool => $path !== ''));
    }

    /**
     * @param list<string> $files Relative paths from repositoryFiles().
     * @return list<Finding>
     */
    private function scanFiles(string $root, array $files): array
    {
        $findings = [];

        foreach ($files as $rel) {
            $full = $root . '/' . $rel;

            if (! is_file($full) || is_link($full) || $this->skippedDir($root, $rel) || $this->ignored($rel)) {
                continue;
            }

            if ($this->isCommittedFile($rel)) {
                $findings[] = $this->committedFile($rel);
            }

            foreach ($this->scanFile($full, $rel) as $finding) {
                $findings[] = $finding;
            }
        }

        return $findings;
    }

    /** @return list<Finding> */
    private function scanFile(string $full, string $rel): array
    {
        if ($this->isBinaryName($rel)) {
            return [];
        }

        // One byte over the limit is enough to see that a file is too large.
        $contents = @file_get_contents($full, length: self::MAX_FILE_BYTES + 1);
        if ($contents === false) {
            $this->unscanned[$rel] = 'could not be read';

            return [];
        }

        return $this->scanContents($contents, $rel);
    }

    /** @return list<Finding> */
    private function scanContents(string $contents, string $path, ?string $location = null): array
    {
        $location ??= $path;

        if ($contents === '' || str_contains(substr($contents, 0, 8000), "\0")) {
            return []; // empty or binary
        }

        if (strlen($contents) > self::MAX_FILE_BYTES) {
            $this->unscanned[$location] = 'larger than 1 MB';

            return [];
        }

        $this->filesScanned++;

        $patterns = self::PATTERNS + self::FILE_PATTERNS;
        if (preg_match(self::APP_KEY_ALLOWED, $path) !== 1) {
            $patterns['Laravel application key'] = self::APP_KEY_PATTERN;
        }

        return $this->search($patterns, $contents, $location);
    }

    private function isBinaryName(string $rel): bool
    {
        return in_array(strtolower(pathinfo($rel, PATHINFO_EXTENSION)), self::BINARY_EXTENSIONS, true);
    }

    /** @param list<Finding> $findings */
    private function walk(string $root, string $relative, array &$findings): void
    {
        $dir = $relative === '' ? $root : $root . '/' . $relative;
        $entries = @scandir($dir);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $rel = $relative === '' ? $entry : $relative . '/' . $entry;
            $full = $root . '/' . $rel;

            if (is_link($full) || $this->skippedDir($root, $rel) || $this->ignored($rel)) {
                continue;
            }

            if (is_dir($full)) {
                $this->walk($root, $rel, $findings);
                continue;
            }

            foreach ($this->scanFile($full, $rel) as $finding) {
                $findings[] = $finding;
            }
        }
    }

    /**
     * Whether a path lies inside a directory that is never scanned: the root-level skip list, or
     * a nested dependency/VCS directory (`node_modules`, `.git`, and Composer `vendor` directories)
     * at any depth, as found in monorepos. A `vendor` directory without `autoload.php` (for example
     * published `resources/views/vendor`) is project code and is still scanned.
     */
    private function skippedDir(string $root, string $relative): bool
    {
        foreach (self::SKIP_DIRS as $dir) {
            if ($relative === $dir || str_starts_with($relative, $dir . '/')) {
                return true;
            }
        }

        $segments = explode('/', $relative);

        foreach ($segments as $index => $segment) {
            if (in_array($segment, self::SKIP_ANYWHERE, true)) {
                return true;
            }

            if ($segment === 'vendor' && is_file($root . '/' . implode('/', array_slice($segments, 0, $index + 1)) . '/autoload.php')) {
                return true;
            }
        }

        return false;
    }

    private function ignored(string $relative): bool
    {
        foreach ($this->ignorePrefixes as $prefix) {
            $prefix = trim($prefix);
            if ($prefix !== '' && ($relative === $prefix || str_starts_with($relative, rtrim($prefix, '/') . '/'))) {
                return true;
            }
        }

        return false;
    }
}
