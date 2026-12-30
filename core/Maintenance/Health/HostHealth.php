<?php
/**
 * ScoutMagic — Copyright (C) 2026 Xavier Dubois and contributors
 * Licensed under AGPL-3.0-or-later. See LICENSE and NOTICE.
 */

declare(strict_types=1);

namespace Core\Maintenance\Health;

use Core\Config\SettingService;
use Core\Http\InsecureBrowserAccess;
use Core\Maintenance\BackupService;
use Core\Maintenance\Portable\PortableKeys;
use Core\Scheduler\CronHealth;
use Core\Scheduler\CronStatus;
use Core\Seo\SitemapService;
use Core\Pdf\PdfCompressor;
use Core\System\CronExecutionFacts;
use Core\System\ShellExecutor;

/**
 * What the site depends on at the host, one line each — the page
 * Configuration › Maintenance › Santé de l'hébergement (issue #619,
 * docs/chantiers/CHANTIER-maintenance.md IT-02).
 *
 * Two halves on purpose: detect() measures, checks() words. Every
 * measurement reuses the probe the feature itself relies on, so this page
 * can never say « présent » about something the feature then fails to
 * find:
 *
 * - ffmpeg and ffprobe as the CRON found them (Core\System\
 *   CronExecutionFacts, #700): the video is transcoded by a task, and the
 *   gallery's video switch reads the same stored facts. The web PHP's own
 *   ability to run a program is a separate line, since the two differ on
 *   shared hosting;
 * - PDF compression as the cron's PHP measured it (CronExecutionFacts, #804);
 * - archive encryption through BackupService::supportsZipEncryption(),
 *   the check that hides the full backup form;
 * - sodium through PortableKeys::hasSodium(), the check that picks the key
 *   derivation of a portable backup.
 *
 * **Disk space is deliberately absent.** It is measured on Configuration ›
 * Stockage, volume by volume; a figure here and another there would be two
 * answers to the same question, one of them wrong. The page links there.
 * The automatic update status is absent too: that is the state of the
 * update, not of the host, and it lives on the Mise à jour page.
 */
final class HostHealth
{
    /** Required by composer.json; below it the code does not even load. */
    public const PHP_MINIMUM = '8.4.0';

    /** The two engines CI runs the whole suite on (docs/developpement.md § Développement). */
    public const MYSQL_TESTED = '8.0.0';
    public const MARIADB_TESTED = '10.11.0';

    /**
     * What webklex/php-imap needs beyond PHP itself — the incoming mail
     * module's client (Modules\InboundMail). Not ext-imap: the library
     * speaks IMAP over its own sockets.
     */
    public const MAIL_EXTENSIONS = ['mbstring', 'openssl', 'iconv', 'fileinfo', 'libxml', 'zip'];

    /** What the first install leaves in the document root, and nothing needs once the site is configured. */
    public const INSTALLER_FILES = ['bootstrap.php', 'token.php'];

    public function __construct(
        private readonly string $storagePath,
        private readonly SettingService $settingService,
        private readonly BackupService $backupService,
        private readonly \PDO $pdo,
        /**
         * The directory holding public/index.php, which is the document
         * root in layout A and one level below it in layout B — where the
         * installer's leftovers are looked for. '' looks nowhere.
         */
        private readonly string $publicDir = '',
    ) {
    }

    /**
     * The installer's files still present (#1582), by name. Looked for
     * where they are written: the document root, which is `$publicDir`
     * itself in layout A and its parent in layout B — the same two places
     * SetupController looks for token.php in.
     *
     * On a configured site — the only one this page is shown on — neither
     * has anything left to do: a bootstrap.php older than #1582 does not
     * see a layout-A installation and writes token.php again, and a
     * token.php reopens the setup wizard the day a full reset removes
     * secrets.enc.
     *
     * @return list<string>
     */
    public static function installerLeftovers(string $publicDir): array
    {
        if ($publicDir === '') {
            return [];
        }
        $publicDir = rtrim($publicDir, '/');
        $found = [];
        foreach (self::INSTALLER_FILES as $file) {
            foreach (array_unique([$publicDir, dirname($publicDir)]) as $dir) {
                if (is_file($dir . '/' . $file)) {
                    $found[] = $file;
                    break;
                }
            }
        }

        return $found;
    }

    /** A robots.txt larger than this is read only this far: the line looked for is short and usually near the top. */
    private const ROBOTS_READ_LIMIT = 65536;

    /**
     * The unit's own robots.txt (#2191), looked for where the web server
     * would serve it — the document root, `$publicDir` in layout A and its
     * parent in layout B, as installerLeftovers() looks — or null.
     */
    public static function customRobotsTxt(string $publicDir): ?string
    {
        if ($publicDir === '') {
            return null;
        }
        $publicDir = rtrim($publicDir, '/');
        foreach (array_unique([$publicDir, dirname($publicDir)]) as $dir) {
            $path = $dir . '/robots.txt';
            if (is_file($path)) {
                $text = @file_get_contents($path, false, null, 0, self::ROBOTS_READ_LIMIT);

                return $text === false ? '' : $text;
            }
        }

        return null;
    }

    /**
     * Measures this host. Spawns a process or two for ffmpeg and ffprobe,
     * and writes then deletes a small zip: called for the one page that
     * shows the result, never from the context the sub-pages share.
     */
    public function detect(): HostFacts
    {
        // Demonstrated, not declared (ShellExecutor::probe()): a host can
        // leave exec() out of disable_functions and still run nothing —
        // and then « ffmpeg absent » would send the operator to install a
        // package that may well be there.
        $shell = ShellExecutor::probe();

        return new HostFacts(
            cron: (new CronHealth($this->storagePath, $this->settingService))->status(),
            shellDeclared: $shell['declared'],
            shellWorks: $shell['works'],
            zipEncryption: $this->backupService->supportsZipEncryption(),
            sodium: PortableKeys::hasSodium(),
            gd: extension_loaded('gd'),
            missingMailExtensions: array_values(array_filter(
                self::MAIL_EXTENSIONS,
                static fn(string $extension): bool => !extension_loaded($extension)
            )),
            phpVersion: PHP_VERSION,
            databaseDriver: $this->pdoAttribute(\PDO::ATTR_DRIVER_NAME),
            databaseVersion: $this->pdoAttribute(\PDO::ATTR_SERVER_VERSION),
            storageWritable: self::isWritableDirectory($this->storagePath),
            shellFunction: $shell['function'],
            shellDetail: $shell['detail'],
            // Measured by the cron, read here (#700): video runs there.
            cronExecution: CronExecutionFacts::read($this->settingService),
            lastInsecureAccessAt: (new InsecureBrowserAccess($this->settingService))->lastObservedAt(),
            measuredAt: time(),
            installerLeftovers: self::installerLeftovers($this->publicDir),
            // The web PHP's own: a countersignature runs in a request (#1532).
            siteGhostscript: (new PdfCompressor($this->storagePath . '/temp'))->ghostscriptAvailable(),
            webCommandsBounded: ShellExecutor::isBounded(),
            siteOrigin: SitemapService::origin((string) ($this->settingService->get('base_url') ?? '')),
            customRobotsTxt: self::customRobotsTxt($this->publicDir),
        );
    }

    /** @return list<HostCheck> in the order the page shows them */
    public static function checks(HostFacts $facts): array
    {
        return [
            self::cronCheck($facts->cron),
            self::secureConnection($facts->lastInsecureAccessAt, $facts->measuredAt),
            self::installerFiles($facts->installerLeftovers),
            self::webExecution($facts),
            self::cronExecution($facts),
            self::commandTimeLimit($facts),
            self::video($facts),
            self::pdfCompression($facts),
            self::pdfTextIsolation($facts),
            self::pdfRasterization($facts),
            self::siteGhostscript($facts->siteGhostscript),
            self::archiveEncryption($facts->zipEncryption),
            self::sodium($facts->sodium),
            self::gd($facts->gd),
            self::mail($facts->missingMailExtensions),
            self::php($facts->phpVersion),
            self::database($facts->databaseDriver, $facts->databaseVersion),
            self::storage($facts->storageWritable),
            self::searchEngines($facts->siteOrigin, $facts->customRobotsTxt),
        ];
    }

    /**
     * Writable by the test that matters — creating a file — rather than by
     * is_writable() alone, which an ACL, a read-only mount or a quota can
     * each contradict.
     */
    public static function isWritableDirectory(string $path): bool
    {
        if (!is_dir($path) || !is_writable($path)) {
            return false;
        }

        $probe = rtrim($path, '/') . '/.host-health-' . bin2hex(random_bytes(6));
        $written = @file_put_contents($probe, 'ok');
        // Removed whatever the outcome: a write cut short by a full quota
        // still leaves the file behind, one per page view.
        @unlink($probe);

        return $written === 2;
    }

    public static function cronCheck(CronStatus $status): HostCheck
    {
        // A cron that fires every minute and never gets to the end of a
        // pass is `active` by its start stamps, and saying « Active »
        // there is the false green issue #1439 was about. Only while it
        // fires: a cron that stopped altogether is « Plus détectée »,
        // whatever its last passes did.
        if ($status->isActive() && $status->passesDoNotFinish()) {
            return self::unfinishedCronCheck($status);
        }

        $seconds = $status->secondsSinceLastSeen() ?? 0;
        [$state, $text] = match ($status->state) {
            CronStatus::STATE_ACTIVE => [
                HostCheck::STATE_OK,
                "Active — dernier passage il y a {$seconds} s" . self::cadence($status->medianIntervalSeconds),
            ],
            CronStatus::STATE_STALE => [
                HostCheck::STATE_MISSING,
                'Plus détectée — dernier passage il y a ' . intdiv($seconds, 60) . ' min',
            ],
            default => [HostCheck::STATE_MISSING, 'Jamais détectée'],
        };

        return new HostCheck(
            'cron',
            'Tâche cron',
            $state,
            $text,
            'Sans elle, rien ne tourne en dehors des visites : ni sauvegarde automatique, ni mise à jour, '
                . 'ni rappel, ni notification.',
            'Ajouter la ligne ci-dessous dans les tâches planifiées de l\'hébergement (rubrique « Tâches '
                . 'planifiées » ou « Cron »).'
        );
    }

    /**
     * The crontab is there and fires; its passes die before the end. Not
     * the crontab line to fix, then — something the pass does kills it,
     * and the journal and the host's limits are where that is found.
     */
    private static function unfinishedCronCheck(CronStatus $status): HostCheck
    {
        $lastEnd = 'dernier passage terminé il y a ' . self::elapsed($status->secondsSinceLastPassEnd() ?? 0);

        return new HostCheck(
            'cron',
            'Tâche cron',
            HostCheck::STATE_DEGRADED,
            "Se déclenche, mais ses passages s'interrompent avant la fin — {$lastEnd}",
            'Une partie des tâches de fond ne s\'exécute pas : sauvegardes, mises à jour, rappels et '
                . 'notifications peuvent rester en attente.',
            'Consulter le journal des événements (Configuration > Journal), puis demander à l\'hébergeur si le '
                . 'processus du cron est arrêté en cours de route (mémoire ou durée maximale dépassée).'
        );
    }

    private static function elapsed(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds . ' s';
        }
        if ($seconds < 7200) {
            return intdiv($seconds, 60) . ' min';
        }

        return intdiv($seconds, 3600) . ' h';
    }

    private static function cadence(?int $medianSeconds): string
    {
        if ($medianSeconds === null || $medianSeconds <= 0) {
            return '';
        }

        return ', cadence ~' . ($medianSeconds < 60 ? $medianSeconds . ' s' : intdiv($medianSeconds, 60) . ' min');
    }

    /**
     * The web PHP's ability to run a program (#700, #804) — shown on its own
     * line, because the cron's can differ.
     *
     * **Nothing on this page depends on it any more**: video, PDF compression
     * and every other background job run in the CRON's PHP, which is measured
     * on the next line. A web PHP that launches nothing is therefore only a
     * problem when the cron does not either — and then there is something to
     * ask the host. When the cron works the line is neutral: « Dégradé » with
     * « Rien à demander » contradicted itself.
     */
    private static function webExecution(HostFacts $facts): HostCheck
    {
        $status = self::shellStatus(
            $facts->shellDeclared,
            $facts->shellWorks,
            $facts->shellFunction,
            $facts->shellDetail
        );
        $title = 'Exécution de commandes (PHP web)';

        if ($facts->shellWorks) {
            return new HostCheck(
                'shell_web',
                $title,
                HostCheck::STATE_OK,
                $status,
                'Ce PHP répond aux visiteurs. La vidéo, la compression des PDF et les tâches de fond '
                    . 'dépendent du PHP du cron, sur la ligne suivante.',
                ''
            );
        }

        // Never measured is unknown, not a verdict: no « neither runs commands », no request to the host.
        if ($facts->cronExecution === null) {
            return new HostCheck(
                'shell_web',
                $title,
                HostCheck::STATE_DEGRADED,
                $status,
                'Ce PHP répond aux visiteurs. Ce qui compte est le PHP du cron, que la tâche planifiée n\'a '
                    . 'pas encore mesuré (ligne suivante).',
                'Attendre le prochain passage du cron (ligne « Tâche cron » ci-dessus).'
            );
        }

        if ($facts->cronExecution->shellWorks) {
            return new HostCheck(
                'shell_web',
                $title,
                HostCheck::STATE_OK,
                $status . ' — le PHP du cron exécute les commandes',
                'Ce PHP répond aux visiteurs et ne lance pas de commandes : la vidéo, la compression des PDF '
                    . 'et les tâches de fond tournent dans le PHP du cron. La contresignature d\'un contrat de '
                    . 'location, elle, tourne dans ce PHP : voyez la ligne « Ghostscript (PHP du site) ».',
                ''
            );
        }

        return new HostCheck(
            'shell_web',
            $title,
            HostCheck::STATE_DEGRADED,
            $status,
            'Ce PHP répond aux visiteurs. La vidéo, la compression des PDF et les tâches de fond '
                . 'dépendent du PHP du cron, sur la ligne suivante : ni l\'un ni l\'autre ne lance de commande.',
            self::shellAsk('le PHP web', $facts->shellDeclared, $facts->shellDetail)
        );
    }

    /** The cron's PHP, measured by public/cron.php, with when (#700). */
    private static function cronExecution(HostFacts $facts): HostCheck
    {
        $cron = $facts->cronExecution;
        if ($cron === null) {
            return new HostCheck(
                'shell_cron',
                'Exécution de commandes (PHP du cron)',
                HostCheck::STATE_DEGRADED,
                'Pas encore vérifiée : la tâche planifiée ne l\'a jamais mesurée',
                'Ce PHP fait tourner les tâches de fond, dont la conversion des vidéos.',
                'Attendre le prochain passage du cron (ligne « Tâche cron » ci-dessus).'
            );
        }

        return new HostCheck(
            'shell_cron',
            'Exécution de commandes (PHP du cron)',
            $cron->shellWorks ? HostCheck::STATE_OK : HostCheck::STATE_MISSING,
            self::shellStatus($cron->shellDeclared, $cron->shellWorks, $cron->shellFunction, $cron->shellDetail)
                . ' — vérifiée ' . self::ago($cron->probedAt, $facts->measuredAt),
            'Ce PHP fait tourner les tâches de fond, dont la conversion des vidéos.',
            self::shellAsk('le PHP du cron (PHP en ligne de commande)', $cron->shellDeclared, $cron->shellDetail)
        );
    }

    /**
     * Without the `timeout` utility an external command runs to its end,
     * however long that takes: accepted by the maintainer (#1584), and shown
     * here so the operator of such a host knows it (#1922). A PHP that can
     * run nothing at all has its own rows.
     */
    private static function commandTimeLimit(HostFacts $facts): HostCheck
    {
        $label = 'Limite de temps des commandes externes';
        $consequence = 'Sans l\'utilitaire « timeout », une commande externe qui se bloque, comme la conversion d\'une '
            . 'vidéo, peut ne jamais être interrompue.';
        $ask = 'Installer l\'utilitaire « timeout » (paquet « coreutils »), dans le PATH du PHP.';
        // A cron never measured has shown nothing, so nothing is concluded for it.
        $cron = $facts->cronExecution;
        if (!$facts->shellWorks && $cron !== null && !$cron->shellWorks) {
            return new HostCheck(
                'command_time_limit',
                $label,
                HostCheck::STATE_DEGRADED,
                'Pas vérifié : aucune commande ne peut être lancée',
                $consequence,
                $ask
            );
        }

        $unbounded = [];
        if ($facts->shellWorks && !$facts->webCommandsBounded) {
            $unbounded[] = 'le PHP web';
        }
        if ($facts->cronExecution?->shellWorks === true && $facts->cronExecution->commandsBounded === false) {
            $unbounded[] = 'le PHP du cron';
        }

        // Never measured is not « all bounded »: the cron is where video runs.
        if ($unbounded === [] && ($cron === null || ($cron->shellWorks && $cron->commandsBounded === null))) {
            return new HostCheck(
                'command_time_limit',
                $label,
                HostCheck::STATE_DEGRADED,
                'Pas encore vérifié pour le PHP du cron',
                $consequence,
                'Attendre le prochain passage du cron (ligne « Tâche cron » ci-dessus).'
            );
        }

        // A cron measured as running nothing has no command to bound: say so,
        // rather than let « nothing unbounded » read as « all bounded ».
        $allBounded = $cron?->shellWorks === false
            ? 'Aucune commande sans limite de temps constatée ; le PHP du cron n\'en lance aucune'
            : 'Aucune commande sans limite de temps constatée';

        return new HostCheck(
            'command_time_limit',
            $label,
            $unbounded === [] ? HostCheck::STATE_OK : HostCheck::STATE_DEGRADED,
            $unbounded === []
                ? $allBounded
                : 'Commandes externes non bornées pour ' . implode(' et ', $unbounded)
                    . ' : l\'utilitaire « timeout » est absent',
            $consequence,
            $ask
        );
    }

    /**
     * Video is transcoded by a task, so this reads the CRON's facts (#700),
     * and asks the host for exactly what is missing there — never for a
     * shell on the web PHP, which the transcoding does not use.
     */
    private static function video(HostFacts $facts): HostCheck
    {
        $consequence = 'Sans eux, la galerie et les groupes refusent le téléversement de vidéos. Les photos ne '
            . 'sont pas concernées.';
        $cron = $facts->cronExecution;

        if ($cron === null) {
            return new HostCheck(
                'ffmpeg',
                'ffmpeg et ffprobe',
                HostCheck::STATE_DEGRADED,
                'Inconnus : la tâche planifiée ne les a pas encore cherchés',
                $consequence,
                'Attendre le prochain passage du cron (ligne « Tâche cron » ci-dessus).'
            );
        }
        if (!$cron->shellWorks) {
            return new HostCheck(
                'ffmpeg',
                'ffmpeg et ffprobe',
                HostCheck::STATE_MISSING,
                'Introuvables : le PHP du cron ne peut lancer aucun programme',
                $consequence,
                self::shellAsk('le PHP du cron (PHP en ligne de commande)', $cron->shellDeclared, $cron->shellDetail)
                    . ' Puis installer ffmpeg.'
            );
        }

        $missing = array_keys(array_filter(
            ['ffmpeg' => $cron->ffmpegPath, 'ffprobe' => $cron->ffprobePath],
            static fn(?string $path): bool => $path === null
        ));
        $when = ' — vérifié ' . self::ago($cron->probedAt, $facts->measuredAt);
        $install = 'Installer ffmpeg (le paquet fournit aussi ffprobe), exécutable par le PHP du cron.';

        if ($missing === []) {
            return new HostCheck(
                'ffmpeg',
                'ffmpeg et ffprobe',
                HostCheck::STATE_OK,
                'Présents pour le cron : ' . $cron->ffmpegPath . ', ' . $cron->ffprobePath . $when,
                $consequence,
                $install
            );
        }

        return new HostCheck(
            'ffmpeg',
            'ffmpeg et ffprobe',
            HostCheck::STATE_MISSING,
            (count($missing) === 2 ? 'Absents pour le cron' : 'Absent pour le cron : ' . $missing[0]) . $when,
            $consequence,
            $install
        );
    }

    /**
     * PDF compression (#700, #804), read from what the CRON's PHP measured —
     * never a detection here: the web PHP may be forbidden to launch any
     * program while the cron compresses very well, and a line measured in
     * the wrong PHP says « Impossible » about a machine that works.
     * **Not blocking**: a degraded line at worst, since nothing is refused
     * without it. The installation advice lives here and only here; the staff
     * page sends its reader to this page.
     */
    public static function pdfCompression(HostFacts $facts): HostCheck
    {
        $consequence = 'Sans outil de compression, les PDF téléversés ne sont pas compressés. Rien n\'est refusé.';
        $tools = [
            PdfCompressor::BACKEND_GHOSTSCRIPT => 'Ghostscript',
            PdfCompressor::BACKEND_QPDF => 'qpdf',
            PdfCompressor::BACKEND_PDFTOCAIRO => 'pdftocairo',
        ];
        $cron = $facts->cronExecution;

        // Includes a measurement stored before the cron looked at PDFs: it
        // will repeat within ten minutes, so this is not a verdict.
        if ($cron === null || !$cron->pdfMeasured()) {
            return new HostCheck(
                'pdf_compression',
                'Compression des PDF',
                HostCheck::STATE_DEGRADED,
                'Pas encore vérifiée : la tâche planifiée ne l\'a jamais mesurée',
                $consequence,
                'Attendre le prochain passage du cron (ligne « Tâche cron » ci-dessus).'
            );
        }

        $when = ' — vérifiée ' . self::ago($cron->probedAt, $facts->measuredAt);
        if (!$cron->pdfProcOpen) {
            return new HostCheck(
                'pdf_compression',
                'Compression des PDF',
                HostCheck::STATE_DEGRADED,
                'Impossible : la fonction proc_open est désactivée pour le PHP du cron' . $when,
                $consequence,
                'Retirer proc_open de la liste disable_functions du PHP du cron (PHP en ligne de commande), '
                    . 'puis installer Ghostscript si ce n\'est pas fait.'
            );
        }
        if (!isset($tools[(string) $cron->pdfBackend])) {
            return new HostCheck(
                'pdf_compression',
                'Compression des PDF',
                HostCheck::STATE_DEGRADED,
                'Aucun outil trouvé pour le PHP du cron (Ghostscript, qpdf ou pdftocairo)' . $when,
                $consequence,
                'Installer Ghostscript (paquet « ghostscript », commande gs), exécutable par le PHP du cron.'
            );
        }

        return new HostCheck(
            'pdf_compression',
            'Compression des PDF',
            HostCheck::STATE_OK,
            'Disponible pour le cron : ' . $tools[(string) $cron->pdfBackend] . $when,
            $consequence,
            'Installer Ghostscript (paquet « ghostscript », commande gs), exécutable par le PHP du cron.'
        );
    }

    /**
     * Whether the cron reads PDFs in a child process (issue #1528). The
     * documents read there arrive by e-mail, from anybody, and a PDF can be
     * built to kill the parser; in a child it costs the child, in the cron
     * it would cost the pass. Read from what the cron measured with the
     * reader itself (`CronExecutionFacts::$pdfTextIsolated`,
     * `PdfTextExtractor::isolates()`): `proc_open` allowed and a PHP
     * command line seen running the worker — `proc_open` alone said green
     * where the reading was not isolated (PR #1645 review). **Not blocking**: without it the reading
     * happens in the pass with decompression bounded, the maintainer's
     * choice; what stays uncontained is a PDF that recurses without end.
     */
    public static function pdfTextIsolation(HostFacts $facts): HostCheck
    {
        $consequence = 'Sans proc_open, le texte des PDF reçus par e-mail est lu dans la tâche planifiée elle-même, '
            . 'avec une décompression bornée : un PDF piégé pour boucler sans fin peut encore arrêter un passage '
            . 'du cron et retarder les tâches qui le suivent.';
        $ask = 'Retirer proc_open de la liste disable_functions du PHP du cron (PHP en ligne de commande), et '
            . 'vérifier que ce PHP peut lancer la commande php du même serveur.';
        $cron = $facts->cronExecution;

        // Includes a measurement stored before #1528: it will repeat within
        // ten minutes, so this is not a verdict.
        if ($cron === null || $cron->pdfTextIsolated === null) {
            return new HostCheck(
                'pdf_text_isolation',
                'Lecture isolée des PDF reçus',
                HostCheck::STATE_DEGRADED,
                'Pas encore vérifiée : la tâche planifiée ne l\'a jamais mesurée',
                $consequence,
                'Attendre le prochain passage du cron (ligne « Tâche cron » ci-dessus).'
            );
        }

        $when = ' — vérifiée ' . self::ago($cron->probedAt, $facts->measuredAt);
        // What the reader itself decides (PdfTextExtractor::isolates(), PR
        // #1645 review): proc_open allowed is not enough — a PHP command
        // line must be found and seen running the worker.
        if ($cron->pdfTextIsolated === false) {
            return new HostCheck(
                'pdf_text_isolation',
                'Lecture isolée des PDF reçus',
                HostCheck::STATE_DEGRADED,
                $cron->pdfProcOpen === false
                    ? 'Lecture dans la tâche planifiée : la fonction proc_open est désactivée pour le PHP du cron'
                        . $when
                    : 'Lecture dans la tâche planifiée : aucun PHP en ligne de commande n\'a pu lire un PDF à part'
                        . $when,
                $consequence,
                $ask
            );
        }

        return new HostCheck(
            'pdf_text_isolation',
            'Lecture isolée des PDF reçus',
            HostCheck::STATE_OK,
            'Chaque PDF reçu est lu dans un processus séparé' . $when,
            $consequence,
            $ask
        );
    }

    /**
     * Whether the cron draws the first page of a PDF that has no text — a
     * scan — under a time limit (issue #1901, `PdfRasterizer::isBounded()`).
     * The PDF arrives by e-mail, from anybody, and a page built to keep
     * Ghostscript drawing for hours would hold the scheduler pass, and the
     * lock every other task waits behind. **Not blocking**: without a way to
     * stop the drawing nothing is drawn, so such a PDF is not read by the AI
     * and its receipt is filed by hand, as when no model is set up.
     */
    public static function pdfRasterization(HostFacts $facts): HostCheck
    {
        $consequence = 'Sans la commande timeout, sans Ghostscript ou sans l\'extension Imagick, un PDF reçu sans '
            . 'texte (un scan) n\'est pas transformé en image : il n\'est pas lu par l\'IA, et son justificatif se '
            . 'classe à la main. C\'est voulu : un rendu qu\'on ne peut pas arrêter pourrait retenir le cron.';
        $ask = 'Vérifier que le serveur fournit la commande timeout, Ghostscript (gs) et l\'extension PHP Imagick '
            . 'pour le PHP du cron.';
        $cron = $facts->cronExecution;

        if ($cron === null || $cron->pdfRasterBounded === null) {
            return new HostCheck(
                'pdf_rasterization',
                'Lecture des PDF scannés',
                HostCheck::STATE_DEGRADED,
                'Pas encore vérifiée : la tâche planifiée ne l\'a jamais mesurée',
                $consequence,
                'Attendre le prochain passage du cron (ligne « Tâche cron » ci-dessus).'
            );
        }

        $when = ' — vérifiée ' . self::ago($cron->probedAt, $facts->measuredAt);
        if ($cron->pdfRasterBounded === false) {
            return new HostCheck(
                'pdf_rasterization',
                'Lecture des PDF scannés',
                HostCheck::STATE_DEGRADED,
                'Les PDF sans texte ne sont pas transformés en image : timeout, Ghostscript ou Imagick manque '
                    . 'pour le PHP du cron' . $when,
                $consequence,
                $ask
            );
        }

        return new HostCheck(
            'pdf_rasterization',
            'Lecture des PDF scannés',
            HostCheck::STATE_OK,
            'Chaque PDF sans texte est dessiné sous une limite de temps' . $when,
            $consequence,
            $ask
        );
    }

    /**
     * Ghostscript for the SITE's PHP (#1532), measured here, in the request
     * that shows the page — the one kind of PHP that countersigns a rental
     * contract. It draws the annotations and filled fields of a PDF the
     * renter sent into its pages, so the contract signed by both parties
     * shows what the manager reviewed. **Not blocking**: without it the
     * manager's browser draws them (MuPDF.js, #1947), and only when that
     * fails too are the pages countersigned as they stand, once confirmed.
     */
    public static function siteGhostscript(?bool $available): HostCheck
    {
        $consequence = 'Sans Ghostscript pour le PHP du site, la copie signée d\'un contrat de location reçue en '
            . 'PDF est préparée dans le navigateur du gestionnaire, plus lentement, pour que ses annotations et '
            . 'ses champs remplis (une signature posée à l\'écran, par exemple) figurent dans le contrat '
            . 'contresigné. Si le navigateur échoue aussi, le gestionnaire la contresigne sans eux, après '
            . 'l\'avoir confirmé.';
        $ask = 'Installer Ghostscript (paquet « ghostscript », commande gs), exécutable par le PHP du site : '
            . 'proc_open ne doit pas figurer dans disable_functions.';
        if ($available === null) {
            return new HostCheck(
                'site_ghostscript',
                'Ghostscript (PHP du site)',
                HostCheck::STATE_DEGRADED,
                'Pas vérifié',
                $consequence,
                $ask
            );
        }

        return new HostCheck(
            'site_ghostscript',
            'Ghostscript (PHP du site)',
            $available ? HostCheck::STATE_OK : HostCheck::STATE_DEGRADED,
            $available ? 'Disponible pour le PHP du site' : 'Absent ou inutilisable pour le PHP du site',
            $consequence,
            $ask
        );
    }

    /** « Possible (exec) », or what failed, in the probe's own words. */
    private static function shellStatus(bool $declared, bool $works, ?string $function, string $detail): string
    {
        if ($works) {
            return 'Possible (' . ($function ?? 'exec') . ')';
        }

        return ($declared ? 'Échoue (' . ($function ?? '?') . ') : ' : 'Interdite : ') . $detail;
    }

    /** What to ask the host for one PHP, with the exact error to copy. */
    private static function shellAsk(string $which, bool $declared, string $detail): string
    {
        return $declared
            ? 'Demander pourquoi une commande lancée par ' . $which . ' n\'aboutit pas (module de sécurité, compte '
                . 'sans shell, montage « noexec », PATH vide). Erreur exacte : ' . $detail . '.'
            : 'Autoriser pour ' . $which . ' une des fonctions exec(), shell_exec(), system() ou passthru(), '
                . 'aujourd\'hui désactivées (disable_functions).';
    }

    /** « il y a 3 min » from two Unix timestamps. */
    private static function ago(int $then, int $now): string
    {
        $seconds = max(0, $now - $then);

        return match (true) {
            $seconds < 60 => 'il y a moins d\'une minute',
            $seconds < 3600 => 'il y a ' . intdiv($seconds, 60) . ' min',
            $seconds < 86400 => 'il y a ' . intdiv($seconds, 3600) . ' h',
            default => 'il y a ' . intdiv($seconds, 86400) . ' j',
        };
    }

    private static function archiveEncryption(bool $supported): HostCheck
    {
        return new HostCheck(
            'archive_encryption',
            'Chiffrement des archives',
            $supported ? HostCheck::STATE_OK : HostCheck::STATE_MISSING,
            $supported ? 'Disponible (AES-256)' : 'Indisponible',
            'Sans lui, la sauvegarde complète et la sauvegarde portable sont indisponibles : une archive '
                . 'qui contient toutes les données ne quitte jamais le serveur en clair. La sauvegarde de '
                . 'la base de données seule reste possible.',
            'Une extension PHP zip construite avec une libzip qui chiffre (libzip 1.2 ou plus récente, '
                . 'avec OpenSSL).'
        );
    }

    private static function sodium(bool $available): HostCheck
    {
        return new HostCheck(
            'sodium',
            'libsodium',
            $available ? HostCheck::STATE_OK : HostCheck::STATE_DEGRADED,
            $available ? 'Disponible (Argon2id)' : 'Absente — repli sur PBKDF2',
            'Sans elle, les sauvegardes portables se chiffrent quand même, mais leur mot de passe résiste '
                . 'moins bien aux essais en série ; et une sauvegarde portable faite sur un serveur qui '
                . 'l\'a ne peut pas être restaurée ici.',
            'Activer l\'extension PHP sodium, livrée avec PHP.'
        );
    }

    private static function gd(bool $loaded): HostCheck
    {
        return new HostCheck(
            'gd',
            'GD',
            $loaded ? HostCheck::STATE_OK : HostCheck::STATE_MISSING,
            $loaded ? 'Disponible' : 'Absente',
            'Sans elle, aucune image n\'est transformée : ni vignettes de la galerie, ni icônes de '
                . 'l\'application installée sur téléphone, ni photos de section.',
            'Activer l\'extension PHP gd, avec la prise en charge de JPEG, PNG et WebP.'
        );
    }

    /** @param list<string> $missing */
    private static function mail(array $missing): HostCheck
    {
        return new HostCheck(
            'mail',
            'Courrier entrant (IMAP)',
            $missing === [] ? HostCheck::STATE_OK : HostCheck::STATE_MISSING,
            $missing === [] ? 'Disponible' : 'Extensions absentes : ' . implode(', ', $missing),
            'Sans elles, le module Courrier entrant ne relève plus aucune boîte aux lettres.',
            'Activer les extensions PHP ' . implode(', ', $missing) . '.'
        );
    }

    private static function php(string $version): HostCheck
    {
        $supported = version_compare($version, self::PHP_MINIMUM, '>=');

        return new HostCheck(
            'php',
            'PHP',
            $supported ? HostCheck::STATE_OK : HostCheck::STATE_MISSING,
            'PHP ' . $version,
            'ScoutMagic demande PHP 8.4 ou plus récent : sur une version plus ancienne, la prochaine mise '
                . 'à jour ne démarre plus.',
            'Passer le site en PHP 8.4 dans le panneau de l\'hébergement.'
        );
    }

    private static function database(string $driver, string $version): HostCheck
    {
        $consequence = 'Sans elle, plus rien ne s\'affiche : toutes les données du site y vivent.';

        if (preg_match('/(\d+\.\d+\.\d+)-MariaDB/i', $version, $mariadb) === 1) {
            return self::versionedDatabase('MariaDB', $mariadb[1], self::MARIADB_TESTED, '10.11', $consequence);
        }
        if ($driver === 'mysql' && preg_match('/^(\d+\.\d+\.\d+)/', $version, $mysql) === 1) {
            return self::versionedDatabase('MySQL', $mysql[1], self::MYSQL_TESTED, '8.0', $consequence);
        }

        // The connection answered — this page could not render otherwise —
        // but it would not say what it is: an unknown engine is not a
        // supported one.
        if ($driver === '' || $version === '') {
            return new HostCheck(
                'database',
                'Base de données',
                HostCheck::STATE_DEGRADED,
                'Moteur ou version illisible',
                $consequence,
                'Vérifier que la base est bien MySQL 8.0 ou MariaDB 10.11 ou plus récente, les deux versions sur '
                    . 'lesquelles ScoutMagic est testé.'
            );
        }

        return new HostCheck(
            'database',
            'Base de données',
            HostCheck::STATE_OK,
            trim($driver . ' ' . $version),
            $consequence,
            ''
        );
    }

    private static function versionedDatabase(
        string $engine,
        string $version,
        string $tested,
        string $testedLabel,
        string $consequence
    ): HostCheck {
        $current = version_compare($version, $tested, '>=');

        return new HostCheck(
            'database',
            'Base de données',
            $current ? HostCheck::STATE_OK : HostCheck::STATE_DEGRADED,
            $engine . ' ' . $version . ($current ? '' : ' — version que ScoutMagic ne teste pas'),
            $consequence,
            "Passer à {$engine} {$testedLabel} ou plus récent, la version sur laquelle "
                . 'chaque mise à jour de ScoutMagic est testée.'
        );
    }

    /**
     * The same state as the « Connexion sécurisée » attention point and
     * notification (#751): what browsers observed, read from
     * {@see InsecureBrowserAccess}, never the scheme PHP sees — which,
     * behind a host terminating TLS, is HTTP on a perfectly secure site.
     */
    public static function secureConnection(?int $lastInsecureAccessAt, int $now): HostCheck
    {
        $active = InsecureBrowserAccess::activeAt($lastInsecureAccessAt, $now);

        return new HostCheck(
            'secure_connection',
            'Connexion sécurisée',
            $active ? HostCheck::STATE_MISSING : HostCheck::STATE_OK,
            match (true) {
                $active && $lastInsecureAccessAt !== null => 'Accès non sécurisé observé '
                    . InsecureBrowserAccess::ago($lastInsecureAccessAt, $now),
                $lastInsecureAccessAt !== null => 'Aucun accès non sécurisé depuis plus de 24 h',
                default => 'Aucun accès non sécurisé observé',
            },
            'Sans elle, les mots de passe et les données des membres circulent en clair entre le '
                . 'navigateur et le serveur.',
            'Activer le certificat HTTPS de l\'hébergement et rediriger l\'adresse en http:// vers https://.'
        );
    }

    /**
     * The first-install files left on the server (#1582). Not blocking —
     * each is still behind a 256-bit token only FTP can read — but neither
     * has a use any more, so the line says which to delete.
     *
     * @param list<string> $leftovers
     */
    public static function installerFiles(array $leftovers): HostCheck
    {
        $count = count($leftovers);

        return new HostCheck(
            'installer_files',
            'Fichiers d\'installation',
            $count === 0 ? HostCheck::STATE_OK : HostCheck::STATE_DEGRADED,
            match ($count) {
                0 => 'Ni bootstrap.php ni token.php ne restent sur le serveur',
                1 => 'Encore présent : ' . $leftovers[0],
                default => 'Encore présents : ' . implode(', ', $leftovers),
            },
            'Ils ne servent qu\'à la première installation. Laissés en place, un ancien bootstrap.php peut '
                . 'recréer token.php, et token.php rouvrirait l\'assistant d\'installation si le site était '
                . 'réinitialisé.',
            'Supprimer ' . ($count > 1 ? 'ces fichiers' : 'ce fichier') . ' via FTP, à la racine du site.'
        );
    }

    /**
     * What search engines are told about the site (#2191): nothing at all
     * without `base_url` — no /sitemap.xml, no canonical address, no
     * structured data — and a sitemap nobody is pointed to when the unit's
     * own robots.txt, which replaces the generated one, does not name it.
     */
    public static function searchEngines(?string $origin, ?string $customRobotsTxt): HostCheck
    {
        // Shown in every state, the OK one included: true whatever the verdict.
        $consequence = 'Sans plan du site, les moteurs de recherche trouvent quand même les pages publiques '
            . 'en suivant les liens, mais plus lentement et sans savoir lesquelles ont changé.';
        if ($origin === null) {
            return new HostCheck(
                'search_engines',
                'Référencement',
                HostCheck::STATE_DEGRADED,
                'Adresse du site (URL de base) non renseignée : pas de plan du site',
                'Sans elle, le site ne publie ni /sitemap.xml, ni adresse canonique, ni données structurées. '
                    . $consequence,
                'Renseigner l\'URL de base dans Installation & serveur (par exemple https://www.unite-exemple.be).'
            );
        }
        $sitemap = $origin . '/sitemap.xml';
        if ($customRobotsTxt !== null && preg_match('/^\s*sitemap\s*:/im', $customRobotsTxt) !== 1) {
            return new HostCheck(
                'search_engines',
                'Référencement',
                HostCheck::STATE_DEGRADED,
                'Le robots.txt déposé à la racine du site ne nomme pas le plan du site',
                'Ce fichier remplace celui que le site génère, qui le nommerait : un moteur ne trouve '
                    . $sitemap . ' que si on le lui soumet. ' . $consequence,
                'Ajouter la ligne « Sitemap: ' . $sitemap . ' » au fichier robots.txt, via FTP.'
            );
        }

        return new HostCheck(
            'search_engines',
            'Référencement',
            HostCheck::STATE_OK,
            'Plan du site publié : ' . $sitemap,
            $consequence,
            'Rien à faire.'
        );
    }

    private static function storage(bool $writable): HostCheck
    {
        return new HostCheck(
            'storage',
            'Écriture dans storage/',
            $writable ? HostCheck::STATE_OK : HostCheck::STATE_MISSING,
            $writable ? 'Possible' : 'Impossible',
            'Sans elle, rien ne s\'enregistre : ni fichier téléversé, ni sauvegarde, ni journal, ni cache.',
            'Rendre le dossier storage/ et son contenu inscriptibles par l\'utilisateur qui fait tourner PHP.'
        );
    }

    private function pdoAttribute(int $attribute): string
    {
        try {
            $value = $this->pdo->getAttribute($attribute);
        } catch (\Throwable) {
            // @catch-unreachable only ATTR_DRIVER_NAME, answered by PDO itself, and ATTR_SERVER_VERSION are
            // asked; pdo_mysql answers the latter from its cached handshake, even after the server killed the
            // connection (measured on MariaDB 10.11), and pdo_sqlite and pdo_pgsql answer it locally. Only a
            // driver this application never connects with refuses it.
            return '';
        }

        return is_scalar($value) ? (string) $value : '';
    }
}
