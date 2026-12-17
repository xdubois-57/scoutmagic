<?php

declare(strict_types=1);

namespace Core\Maintenance;

use Core\Config\SettingService;

/**
 * The development channel's last look at its branch (issue #1869): the head
 * seen, when, and which repository and branch it was read from. The source
 * travels with the pair because a read can finish after the admin changed
 * the branch or the repository — its result then describes something the
 * site no longer tracks, and read() treats it as no check at all.
 */
final class DevBranchObservation
{
    public const CHECKED_AT_KEY = 'update_dev_checked_at';
    public const LATEST_KEY = 'update_dev_latest_version';
    public const SOURCE_KEY = 'update_dev_checked_source';

    /**
     * The repository and branch the site tracks right now, as stored with
     * an observation.
     */
    public static function currentSource(SettingService $settings): string
    {
        return self::source(
            (string) ($settings->get('update_github_owner') ?: ''),
            (string) ($settings->get('update_github_repo') ?: ''),
            (string) ($settings->get('dev_update_branch') ?: 'main')
        );
    }

    public static function source(string $owner, string $repo, string $branch): string
    {
        return strtolower(trim($owner)) . '/' . strtolower(trim($repo)) . '@' . trim($branch);
    }

    /**
     * Records a head read from $source. Bookkeeping: a failure to write
     * never fails the request it rides on.
     *
     * @return string the raw timestamp written
     */
    public static function record(SettingService $settings, string $version, string $source): string
    {
        $checkedAt = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        try {
            // One write, so a check time never stands beside an older head.
            $settings->setManyInternal([
                self::CHECKED_AT_KEY => $checkedAt,
                self::LATEST_KEY => $version,
                self::SOURCE_KEY => $source,
            ]);
        } catch (\Throwable) {
            // An unregistered setting must not turn a good check into a 500.
        }

        return $checkedAt;
    }

    /**
     * The last observation, or two empty strings when none was made of the
     * repository and branch tracked now.
     *
     * @return array{checked_at: string, latest: string}
     */
    public static function read(SettingService $settings): array
    {
        $source = (string) ($settings->get(self::SOURCE_KEY) ?: '');
        if ($source !== self::currentSource($settings)) {
            return ['checked_at' => '', 'latest' => ''];
        }

        return [
            'checked_at' => (string) ($settings->get(self::CHECKED_AT_KEY) ?: ''),
            'latest' => (string) ($settings->get(self::LATEST_KEY) ?: ''),
        ];
    }
}
