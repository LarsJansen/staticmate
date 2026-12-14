<?php
declare(strict_types=1);

namespace StaticMate;

use Mcp\Server\Capability\Discovery\SchemaValidator;

/** Optional, short-lived diagnostics for the OAuth image upload tool. */
final class ImageUploadDiagnostics extends SchemaValidator
{
    public function __construct(
        private readonly array $fileSchema,
        private readonly ImageDownloader $downloader,
        private readonly string $logPath,
    ) {
        parent::__construct();
    }

    public function validateAgainstJsonSchema(mixed $data, array|object $schema): array
    {
        $errors = parent::validateAgainstJsonSchema($data, $schema);
        if (is_array($schema) && ($schema['properties']['file'] ?? null) === $this->fileSchema
            && isset($schema['properties']['base64']) && $data instanceof \stdClass) {
            $this->write($this->describe($data, $errors));
        }
        return $errors;
    }

    private function describe(\stdClass $arguments, array $errors): array
    {
        $file = $arguments->file ?? null;
        $isObject = $file instanceof \stdClass;
        $candidate = is_string($file) ? $file : null;
        $field = $candidate === null ? null : 'file';
        if ($isObject) {
            foreach (['download_url', 'downloadUrl', 'url', 'download_link'] as $name) {
                if (is_string($file->{$name} ?? null)) {
                    $candidate = $file->{$name};
                    $field = $name;
                    break;
                }
            }
        }
        $parts = $candidate === null ? false : parse_url($candidate);
        $scheme = strtolower($parts['scheme'] ?? '');
        $networkScheme = in_array($scheme, ['http', 'https', 'ftp', 'ftps', 'sftp'], true);
        $networkUrl = $networkScheme || ($scheme === '' && str_starts_with($candidate ?? '', '//'));
        $host = $networkUrl ? ($parts['host'] ?? null) : null;
        $shape = match (true) {
            $isObject => 'attachment_object',
            is_string($file) && $networkUrl => 'url_string',
            is_string($file) => 'opaque_reference_string',
            default => 'other',
        };
        $event = [
            'utc' => gmdate(DATE_ATOM),
            'tool' => 'upload_image',
            'file_type' => self::fieldType($arguments, 'file'),
            'file_shape' => $shape,
            'base64_type' => self::fieldType($arguments, 'base64'),
            'candidate_field' => $field,
            'url_scheme' => match (true) {
                $scheme === '' => null,
                $networkScheme, in_array($scheme, ['file', 'data', 'blob', 'sediment', 'file-service'], true) => $scheme,
                default => 'other',
            },
            'url_hostname' => self::hostname($host),
        ];
        if ($isObject) {
            $event['download_url_type'] = self::fieldType($file, 'download_url');
            $event['file_id_type'] = self::fieldType($file, 'file_id');
        }
        if ($errors !== []) {
            $safePointers = ['/', '/file', '/file/download_url', '/file/file_id', '/file/mime_type',
                '/file/file_name', '/base64', '/id', '/replaceImageId'];
            $safeKeywords = ['type', 'required', 'additionalProperties', 'oneOf', 'not', 'minLength', 'maxLength'];
            $event['rejection'] = 'mcp_argument_schema';
            $event['schema_conditions'] = array_map(static fn (array $error) => [
                'field' => in_array($error['pointer'], $safePointers, true) ? $error['pointer'] : '(other)',
                'rule' => in_array($error['keyword'], $safeKeywords, true) ? $error['keyword'] : 'other',
            ], array_slice($errors, 0, 8));
        } elseif ($field === 'download_url') {
            if (strlen($candidate) > 4096) {
                $event['rejection'] = 'download_url_byte_limit';
            } elseif (strlen($file->file_id) > 512) {
                $event['rejection'] = 'file_id_byte_limit';
            } elseif (strlen($file->mime_type ?? '') > 512 || strlen($file->file_name ?? '') > 512) {
                $event['rejection'] = 'optional_metadata_byte_limit';
            } else {
                $event['rejection'] = $this->downloader->inspectUrl($candidate)['rejection'];
            }
        }
        return $event;
    }

    private static function fieldType(\stdClass $object, string $key): string
    {
        if (!property_exists($object, $key)) {
            return 'missing';
        }
        return $object->{$key} instanceof \stdClass ? 'object' : gettype($object->{$key});
    }

    private static function hostname(?string $host): ?string
    {
        if ($host === null) {
            return null;
        }
        if (strtolower($host) === 'localhost' || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
            return strtolower($host);
        }
        // Keep DNS names, including an optional final dot, separate from all other URL data.
        // Suppress unusually long labels and labels with JWT-style token markers.
        if (strlen($host) > 253 || preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,30}[a-z0-9])?\.)+[a-z]{2,24}\.?$/iD', $host) !== 1
            || preg_match('/(?:^|\.)eyj/i', $host)) {
            return '(redacted)';
        }
        return strtolower($host);
    }

    private function write(array $event): void
    {
        // Require a provisioned owner-only regular file inside private state. Never create it.
        clearstatcache(true, $this->logPath);
        $expected = @lstat($this->logPath);
        if ($expected === false || ($expected['mode'] & 0170077) !== 0100000 || $expected['nlink'] !== 1) {
            return;
        }
        $stream = @fopen($this->logPath, 'r+b');
        if ($stream === false) {
            return;
        }
        try {
            $actual = fstat($stream);
            if ($actual !== false && $actual['dev'] === $expected['dev'] && $actual['ino'] === $expected['ino']
                && ($actual['mode'] & 0170077) === 0100000 && $actual['nlink'] === 1
                && flock($stream, LOCK_EX | LOCK_NB) && fseek($stream, 0, SEEK_END) === 0) {
                $size = ftell($stream);
                $line = json_encode($event, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
                if ($size !== false && $size + strlen($line) <= 32000) {
                    @fwrite($stream, $line);
                }
            }
        } finally {
            fclose($stream);
        }
    }
}
