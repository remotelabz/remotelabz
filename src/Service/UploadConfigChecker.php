<?php

namespace App\Service;

/**
 * Vérifie que l'environnement du SAPI courant (celui qui traite les uploads)
 * permet réellement les uploads de gros fichiers (ISO, images).
 *
 * Attention : ini_get() lit la configuration du SAPI qui exécute le code.
 * Sous CLI les valeurs peuvent différer de celles du SAPI web — c'est pour
 * ça que l'endpoint /api/uploads/check existe : il fait tourner ce checker
 * sous le SAPI web, qui est la vérité de terrain.
 */
class UploadConfigChecker
{
    public const STATUS_OK = 'ok';
    public const STATUS_WARNING = 'warning';
    public const STATUS_ERROR = 'error';

    private const SEVERITY_ERROR = 'error';
    private const SEVERITY_WARNING = 'warning';

    /** Limite d'upload en dessous de laquelle les gros fichiers (ISO/images) sont à risque. */
    private int $minUploadBytes;

    private string $imageDirectory;
    private string $isoDirectory;

    public function __construct(string $imageDirectory, string $isoDirectory, int $minUploadBytes = 1073741824)
    {
        $this->imageDirectory = rtrim($imageDirectory, '/');
        $this->isoDirectory = rtrim($isoDirectory, '/');
        $this->minUploadBytes = $minUploadBytes;
    }

    /**
     * @return array{
     *   status: string,
     *   sapi: string,
     *   limits: array{
     *     upload_max_filesize: int,
     *     post_max_size: int,
     *     max_input_time: int,
     *     max_execution_time: int,
     *     effective_max_bytes: int,
     *     effective_max: string
     *   },
     *   filesystem: array,
     *   issues: array<array{code: string, severity: string, message: string, fix: string}>
     * }
     */
    public function check(): array
    {
        $uploadMax = self::toBytes((string) $this->getIni('upload_max_filesize'));
        $postMax = self::toBytes((string) $this->getIni('post_max_size'));
        $maxInputTime = (int) $this->getIni('max_input_time');
        $maxExecutionTime = (int) $this->getIni('max_execution_time');
        $tmpDir = (string) $this->getIni('upload_tmp_dir');

        $issues = [];

        // --- Limites PHP -------------------------------------------------
        if (0 === $uploadMax || $uploadMax < $this->minUploadBytes) {
            $issues[] = [
                'code' => 'upload_max_filesize_too_small',
                'severity' => self::SEVERITY_ERROR,
                'message' => sprintf(
                    'upload_max_filesize is %s (minimum recommended: %s) — large uploads will be silently rejected by PHP',
                    $this->describeBytes($uploadMax),
                    $this->describeBytes($this->minUploadBytes)
                ),
                'fix' => 'Raise upload_max_filesize (e.g. 20G) in the web SAPI ini, e.g. /etc/php/<version>/apache2/conf.d/99-remotelabz-upload.ini, then reload PHP',
            ];
        }

        if (0 !== $postMax && $postMax < $uploadMax) {
            $issues[] = [
                'code' => 'post_max_size_below_upload_max',
                'severity' => self::SEVERITY_ERROR,
                'message' => sprintf(
                    'post_max_size (%s) is below upload_max_filesize (%s) — PHP empties the whole request body',
                    $this->describeBytes($postMax),
                    $this->describeBytes($uploadMax)
                ),
                'fix' => 'Set post_max_size >= upload_max_filesize in the web SAPI ini (e.g. 21G vs 20G)',
            ];
        }

        if (0 === $maxInputTime) {
            $issues[] = [
                'code' => 'max_input_time_zero',
                'severity' => self::SEVERITY_ERROR,
                'message' => 'max_input_time is 0 (default 60 s) — PHP aborts any upload lasting more than a minute',
                'fix' => 'Set max_input_time = -1 in the web SAPI ini',
            ];
        }

        if ($maxExecutionTime < 3600) {
            $issues[] = [
                'code' => 'max_execution_time_low',
                'severity' => self::SEVERITY_WARNING,
                'message' => sprintf('max_execution_time is %d s — a slow upload (or OVA conversion) may be cut off', $maxExecutionTime),
                'fix' => 'Set max_execution_time = 3600 (or more) in the web SAPI ini',
            ];
        }

        // --- Répertoires --------------------------------------------------
        $tmpInfo = $this->inspectDirectory('' === $tmpDir ? sys_get_temp_dir() : $tmpDir, true);
        if ('' === $tmpDir) {
            $issues[] = [
                'code' => 'upload_tmp_dir_default',
                'severity' => self::SEVERITY_WARNING,
                'message' => 'upload_tmp_dir is not set (default /tmp) — a small tmpfs or an Apache PrivateTmp can break large uploads',
                'fix' => 'Set upload_tmp_dir to a dedicated directory on the main disk (e.g. /opt/remotelabz/var/upload-tmp)',
            ];
        }
        if (!$tmpInfo['writable']) {
            $issues[] = [
                'code' => 'upload_tmp_dir_not_writable',
                'severity' => self::SEVERITY_ERROR,
                'message' => 'upload_tmp_dir "'.$tmpInfo['path'].'" is not writable by the web user',
                'fix' => 'Create the directory and give it to the PHP user (chown www-data:www-data)',
            ];
        } elseif (null !== $tmpInfo['free_bytes'] && $tmpInfo['free_bytes'] < $this->minUploadBytes) {
            $issues[] = [
                'code' => 'upload_tmp_dir_disk_low',
                'severity' => self::SEVERITY_ERROR,
                'message' => sprintf('Only %s free on the upload_tmp_dir filesystem — uploads larger than that fail mid-transfer', $this->describeBytes($tmpInfo['free_bytes'])),
                'fix' => 'Free disk space or point upload_tmp_dir to a larger filesystem',
            ];
        }

        $imageInfo = $this->inspectDirectory($this->imageDirectory, false);
        $isoInfo = $this->inspectDirectory($this->isoDirectory, false);
        foreach ([['images', $imageInfo], ['ISOs', $isoInfo]] as [$label, $info]) {
            if (!$info['exists']) {
                $issues[] = [
                    'code' => 'upload_directory_missing',
                    'severity' => self::SEVERITY_ERROR,
                    'message' => sprintf('Upload destination for %s does not exist: %s', $label, $info['path']),
                    'fix' => 'Create the directory (mkdir -p) and give it to the web user',
                ];
                continue;
            }
            if (!$info['writable']) {
                $issues[] = [
                    'code' => 'upload_directory_not_writable',
                    'severity' => self::SEVERITY_ERROR,
                    'message' => sprintf('Upload destination for %s is not writable: %s', $label, $info['path']),
                    'fix' => 'chown the directory to the PHP user (e.g. www-data:www-data)',
                ];
            } elseif (null !== $info['free_bytes'] && $info['free_bytes'] < $this->minUploadBytes) {
                $issues[] = [
                    'code' => 'upload_directory_disk_low',
                    'severity' => self::SEVERITY_WARNING,
                    'message' => sprintf('Only %s free on the %s upload destination (%s)', $this->describeBytes($info['free_bytes']), $label, $info['path']),
                    'fix' => 'Free disk space or move the upload directory to a larger filesystem',
                ];
            }
        }

        // --- Taille maximale effective ------------------------------------
        $candidates = array_filter([
            $uploadMax > 0 ? $uploadMax : null,
            $postMax > 0 ? $postMax : null,
            $tmpInfo['free_bytes'],
            $imageInfo['free_bytes'],
            $isoInfo['free_bytes'],
        ], static fn ($v) => null !== $v && $v > 0);
        $effective = empty($candidates) ? 0 : min($candidates);

        $status = self::STATUS_OK;
        foreach ($issues as $issue) {
            if (self::SEVERITY_ERROR === $issue['severity']) {
                $status = self::STATUS_ERROR;
                break;
            }
        }
        if (self::STATUS_OK === $status && !empty($issues)) {
            $status = self::STATUS_WARNING;
        }

        return [
            'status' => $status,
            'sapi' => \PHP_SAPI,
            'limits' => [
                'upload_max_filesize' => $uploadMax,
                'post_max_size' => $postMax,
                'max_input_time' => $maxInputTime,
                'max_execution_time' => $maxExecutionTime,
                'effective_max_bytes' => $effective,
                'effective_max' => $this->describeBytes($effective),
            ],
            'filesystem' => [
                'upload_tmp_dir' => $tmpInfo,
                'image_directory' => $imageInfo,
                'iso_directory' => $isoInfo,
            ],
            'issues' => $issues,
        ];
    }

    /**
     * Point de test : lecture de l'ini du SAPI courant.
     */
    protected function getIni(string $key): string
    {
        return (string) ini_get($key);
    }

    /**
     * @return array{path: string, exists: bool, writable: bool, free_bytes: ?int}
     */
    private function inspectDirectory(string $path, bool $isTmp): array
    {
        $exists = is_dir($path);

        return [
            'path' => $path,
            'exists' => $exists,
            'writable' => $exists && is_writable($path),
            'free_bytes' => $exists ? (int) @disk_free_space($path) : null,
        ];
    }

    /** Convertit un taille d'ini PHP ("20G", "512M", "104857600") en octets. */
    public static function toBytes(string $size): int
    {
        $size = trim($size);
        if ('' === $size) {
            return 0;
        }

        $unit = strtolower(substr($size, -1));
        $bytes = (int) $size;

        switch ($unit) {
            case 'g':
                $bytes *= 1024;
                // no break
            case 'm':
                $bytes *= 1024;
                // no break
            case 'k':
                $bytes *= 1024;
        }

        return $bytes;
    }

    public function describeBytes(int $bytes): string
    {
        return UploadLimit::format($bytes);
    }
}
