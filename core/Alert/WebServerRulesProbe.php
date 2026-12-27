<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Alert;

use Core\Config\SettingService;
use Core\Http\BoundedHttpClient;
use Core\Http\ErrorHandler;
use Core\Storage\Location\WebServedArea;

/**
 * Asks the site, at its own public address, for files the web server must
 * refuse — the installer's acceptance gate, run again every day (issue #2104).
 *
 * The `.htaccess` rules are the only barrier between a single-tree
 * installation's `storage/` and the Internet, and the installer checks them
 * once, the day it runs. A host that stops applying `.htaccess` afterwards
 * (`AllowOverride None`, a migration, a new control panel) serves the master
 * key, the backups and the session files, and executes an uploaded `.php`,
 * while the only visible sign is that the site has stopped working.
 *
 * **What is asked for.** Witness files written for the occasion with a
 * random content, created only where nothing is (never overwriting) and
 * removed right after if still as written; two real files are only read:
 *
 * - a control file in the document root, which MUST be served as written —
 *   when it is not, nothing else proves anything, and the reading is
 *   « impossible », never « protected »;
 * - a dotfile in the document root;
 * - `error_log` in the document root, PHP's usual relative log name — when
 *   a real one is there, it is left untouched and the answer is compared
 *   with its first bytes, read here and sent nowhere;
 * - in the single-tree layout only, a file and a `.php` file under
 *   `storage/`, where every upload goes, and PHP's own log there when it
 *   exists ({@see ErrorHandler::confineErrorLog()}), compared like a real
 *   `error_log`. In the public-directory layout `storage/` is outside the
 *   document root and has no address.
 *
 * A witness that could not be written, or got no answer at all, was not
 * tested: unless another one was served, the reading is « impossible » —
 * never « all refused » on a pass that proved nothing.
 *
 * **The address is `base_url`**, the one the superadmin gave the setup
 * wizard and every e-mail link is built from — never the `Host` of a request,
 * which a visitor chooses, and there is no request on the command line
 * anyway. Nothing is sent but a GET without credentials, no redirection is
 * followed (a witness that answers 3xx is not served; a control that does
 * says the address is not the one the site answers on), and no answer body
 * is kept: the reading names the witnesses served, never what they held.
 *
 * **Not through `SsrfUrlValidator`, on purpose.** The address asked for is
 * the site itself, which a self-hosted or internal installation reaches at a
 * private or loopback address that the validator would refuse — the check
 * would be « impossible » exactly where it is often needed. What it could
 * be pointed at instead is bounded: `base_url` is set by a superadmin only,
 * the paths are random names of files the probe just wrote, nothing but a
 * GET without credentials or a body goes out, and an answer is never shown
 * to anybody — it is compared with a random token and dropped, so the only
 * thing learnt from another host is « it did not echo our token ».
 */
class WebServerRulesProbe
{
    public const OK = 'ok';
    public const EXPOSED = 'exposed';
    public const IMPOSSIBLE = 'impossible';

    /** A witness's name as the attention point says it, keyed by its id. */
    public const WITNESS_LABELS = [
        'dotfile' => 'un fichier caché à la racine du site',
        'error_log' => 'le journal d\'erreurs PHP (error_log)',
        'storage_file' => 'un fichier du dossier storage/',
        'storage_php' => 'un fichier PHP du dossier storage/',
        'php_error_log' => 'le journal d\'erreurs PHP du site (storage/logs/)',
    ];

    private const TIMEOUT_SECONDS = 10.0;

    /** Enough to compare a witness; nothing more of an answer is read. */
    private const MAX_BYTES = 4096;

    /** @var array{status: string, exposed: list<string>, reason: string}|null */
    private ?array $reading = null;

    public function __construct(
        private readonly SettingService $settings,
        private readonly string $basePath,
        private readonly BoundedHttpClient $http = new BoundedHttpClient()
    ) {
    }

    /**
     * Run once per instance: the two checks that read it share one pass.
     *
     * @return array{status: string, exposed: list<string>, reason: string}
     *         `exposed` lists witness ids ({@see WITNESS_LABELS}); `reason`
     *         says, in French, why the reading is impossible
     */
    public function read(): array
    {
        return $this->reading ??= $this->probe();
    }

    /** @return array{status: string, exposed: list<string>, reason: string} */
    private function probe(): array
    {
        $base = self::baseUrl((string) ($this->settings->get('base_url') ?? ''));
        if ($base === null) {
            return self::impossible('l\'adresse publique du site n\'est pas renseignée ou n\'est pas une adresse web');
        }

        $documentRoot = $this->documentRoot();
        $token = 'scoutmagic-witness-' . bin2hex(random_bytes(8));
        /** @var array<string, string> $written */
        $written = [];

        try {
            $control = 'scoutmagic-witness-' . bin2hex(random_bytes(6)) . '.txt';
            if (!$this->write($documentRoot . '/' . $control, $token, $written)) {
                return self::impossible('le site n\'a pas pu écrire un fichier témoin dans sa racine web');
            }
            $answer = $this->fetch($base, $control);
            if ($answer['status'] === null) {
                return self::impossible('le site n\'a pas pu se joindre à son adresse publique (' . $base . ')');
            }
            if ($answer['status'] !== 200 || $answer['body'] !== $token) {
                return self::impossible(
                    'le site ne se retrouve pas à son adresse publique (' . $base . ' répond '
                    . $answer['status'] . ' pour un fichier témoin qui doit être servi)'
                );
            }

            $exposed = [];
            $untested = [];
            foreach ($this->witnesses($documentRoot) as $id => $witness) {
                [$path, $url, $readOnly] = $witness;
                $existing = is_file($path);
                if (!$existing && ($readOnly || !$this->write($path, $token, $written))) {
                    if (!$readOnly) {
                        $untested[] = $id;
                    }
                    continue;
                }
                $answer = $this->fetch($base, $url);
                if ($answer['status'] === null) {
                    $untested[] = $id;
                    continue;
                }
                $expected = $existing ? self::head($path, strlen((string) $answer['body'])) : $token;
                if (self::served($answer, $expected, $id === 'storage_php' ? $token : null)) {
                    $exposed[] = $id;
                }
            }

            // A witness that could not be written, or got no answer, was not
            // tested: « all refused » is only said of a complete pass, or a
            // standing alert would clear on a check that proved nothing
            // (review of PR #2132). A confirmed exposure is reported anyway.
            if ($exposed === [] && $untested !== []) {
                $names = array_map(
                    static fn (string $id): string => self::WITNESS_LABELS[$id] ?? $id,
                    $untested
                );

                return self::impossible(
                    'certains fichiers témoins n\'ont pas pu être écrits ou n\'ont pas reçu de réponse ('
                    . implode(', ', $names) . ')'
                );
            }

            return ['status' => $exposed === [] ? self::OK : self::EXPOSED, 'exposed' => $exposed, 'reason' => ''];
        } finally {
            foreach ($written as $file => $content) {
                // Removed only as written: a PHP worker that took the path
                // since (a host-locked `error_log`) keeps what it wrote.
                if (@file_get_contents($file) === $content) {
                    @unlink($file);
                }
            }
        }
    }

    /**
     * The witnesses beside the control, by id: where each is written, the
     * path it answers on below the public address, and whether it is only
     * read — a real file asked for when it exists, never written.
     *
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    private function witnesses(string $documentRoot): array
    {
        $suffix = bin2hex(random_bytes(6));
        $witnesses = [
            'dotfile' => [$documentRoot . '/.scoutmagic-witness-' . $suffix, '.scoutmagic-witness-' . $suffix, false],
            'error_log' => [$documentRoot . '/error_log', 'error_log', false],
        ];
        if (WebServedArea::isLayoutB($this->basePath)) {
            $storage = rtrim($this->basePath, '/') . '/storage';
            $witnesses['storage_file'] = [
                $storage . '/scoutmagic-witness-' . $suffix . '.txt',
                'storage/scoutmagic-witness-' . $suffix . '.txt',
                false,
            ];
            $witnesses['storage_php'] = [
                $storage . '/scoutmagic-witness-' . $suffix . '.php',
                'storage/scoutmagic-witness-' . $suffix . '.php',
                false,
            ];
            // Where ErrorHandler::confineErrorLog() now puts PHP's log.
            $witnesses['php_error_log'] = [
                $storage . '/logs/' . ErrorHandler::PHP_ERROR_LOG,
                'storage/logs/' . ErrorHandler::PHP_ERROR_LOG,
                true,
            ];
        }

        return $witnesses;
    }

    /**
     * Served is « 200 with what was written ». A `.php` witness holds a line
     * that prints the token, so it is caught executed and served as source
     * alike: either way the token is in the answer.
     *
     * @param array{status: ?int, body: ?string} $answer
     */
    private static function served(array $answer, string $expected, ?string $phpToken): bool
    {
        if ($answer['status'] !== 200 || $answer['body'] === null || $answer['body'] === '') {
            return false;
        }
        if ($phpToken !== null) {
            return str_contains($answer['body'], $phpToken);
        }

        return $answer['body'] === $expected;
    }

    /**
     * Created, never overwritten (`x`): a file that appeared since it was
     * looked for is somebody else's.
     *
     * @param array<string, string> $written path => content, for the cleanup
     */
    private function write(string $path, string $token, array &$written): bool
    {
        $content = str_ends_with($path, '.php') ? '<?php echo \'' . $token . '\';' : $token;
        $handle = @fopen($path, 'x');
        if ($handle === false) {
            return false;
        }
        $complete = fwrite($handle, $content) === strlen($content);
        fclose($handle);
        if (!$complete) {
            @unlink($path);

            return false;
        }
        $written[$path] = $content;

        return true;
    }

    /** @return array{status: ?int, body: ?string} */
    private function fetch(string $base, string $path): array
    {
        $url = $base . '/' . implode('/', array_map('rawurlencode', explode('/', $path)));
        $response = $this->http->request('GET', $url, [], null, self::TIMEOUT_SECONDS, null, self::MAX_BYTES, 0);

        return ['status' => $response->status(), 'body' => $response->body];
    }

    /**
     * The directory the public address serves: the installation's root in
     * the single-tree layout, the front controller's directory otherwise —
     * `public/`, or the document root its contents were merged into.
     */
    private function documentRoot(): string
    {
        $root = rtrim($this->basePath, '/');
        if (WebServedArea::isLayoutB($root)) {
            return $root;
        }
        foreach (glob($root . '/*/cron.php') ?: [] as $cron) {
            if (is_file(dirname($cron) . '/index.php')) {
                return dirname($cron);
            }
        }

        return $root . '/public';
    }

    /** The first bytes of a real file, to compare with what the web server answered. */
    private static function head(string $path, int $length): string
    {
        if ($length <= 0) {
            return '';
        }
        $head = @file_get_contents($path, false, null, 0, $length);

        return is_string($head) ? $head : '';
    }

    /** `base_url` as an origin and path without a trailing slash, or null when unusable. */
    public static function baseUrl(string $configured): ?string
    {
        $configured = rtrim(trim($configured), '/');
        $parts = parse_url($configured);
        if (!is_array($parts)) {
            return null;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || ($parts['host'] ?? '') === '') {
            return null;
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }

        return $configured;
    }

    /** @return array{status: string, exposed: list<string>, reason: string} */
    private static function impossible(string $reason): array
    {
        return ['status' => self::IMPOSSIBLE, 'exposed' => [], 'reason' => $reason];
    }
}
