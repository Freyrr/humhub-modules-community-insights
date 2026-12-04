<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\communityInsights\services;

use Yii;

/**
 * Groups the files by type, from the MIME type HumHub stored on upload
 * (and the extension when the MIME type says nothing).
 */
class FileCategory
{
    public const IMAGE = 'image';
    public const VIDEO = 'video';
    public const AUDIO = 'audio';
    public const PDF = 'pdf';
    public const DOCUMENT = 'document';
    public const ARCHIVE = 'archive';
    public const TEXT = 'text';
    public const OTHER = 'other';

    /** In the order they are shown. */
    public const ALL = [self::IMAGE, self::VIDEO, self::AUDIO, self::PDF, self::DOCUMENT, self::ARCHIVE, self::TEXT, self::OTHER];

    /** Office and similar documents: text, spreadsheets, presentations. */
    private const DOCUMENT_TYPES = [
        'application/msword',
        'application/rtf',
        'text/rtf',
        'application/vnd.ms-excel',
        'application/vnd.ms-powerpoint',
        'application/vnd.visio',
        'application/vnd.oasis.opendocument.',
        'application/vnd.openxmlformats-officedocument.',
        'application/vnd.ms-word.',
        'application/vnd.ms-excel.',
        'application/vnd.ms-powerpoint.',
        'application/vnd.apple.',
        'text/csv',
    ];

    private const ARCHIVE_TYPES = [
        'application/zip',
        'application/x-zip-compressed',
        'application/x-7z-compressed',
        'application/x-rar-compressed',
        'application/vnd.rar',
        'application/x-tar',
        'application/gzip',
        'application/x-gzip',
        'application/x-bzip2',
        'application/x-xz',
    ];

    private const EXTENSIONS = [
        self::IMAGE => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'svg', 'tif', 'tiff', 'heic', 'heif', 'avif'],
        self::VIDEO => ['mp4', 'm4v', 'mov', 'avi', 'mkv', 'webm', 'wmv', 'mpg', 'mpeg'],
        self::AUDIO => ['mp3', 'm4a', 'wav', 'ogg', 'oga', 'flac', 'aac', 'wma', 'opus'],
        self::PDF => ['pdf'],
        self::DOCUMENT => ['doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'rtf', 'csv', 'pages', 'numbers', 'key', 'vsdx'],
        self::ARCHIVE => ['zip', '7z', 'rar', 'tar', 'gz', 'tgz', 'bz2', 'xz'],
        self::TEXT => ['txt', 'md', 'log', 'xml', 'json', 'html', 'htm'],
    ];

    /** The extensions of a category, used when the MIME type says nothing. */
    public static function extensions(string $category): array
    {
        return self::EXTENSIONS[$category] ?? [];
    }

    public static function of(?string $mimeType, ?string $fileName = null): string
    {
        $mime = strtolower(trim((string)$mimeType));
        // "image/jpeg; charset=binary" -> "image/jpeg"
        $mime = trim(explode(';', $mime)[0]);

        if ($mime === 'application/pdf') {
            return self::PDF;
        }
        foreach (self::DOCUMENT_TYPES as $type) {
            if ($mime === $type || (str_ends_with($type, '.') && str_starts_with($mime, $type))) {
                return self::DOCUMENT;
            }
        }
        if (in_array($mime, self::ARCHIVE_TYPES, true)) {
            return self::ARCHIVE;
        }
        foreach ([self::IMAGE, self::VIDEO, self::AUDIO, self::TEXT] as $category) {
            if (str_starts_with($mime, $category . '/')) {
                return $category;
            }
        }

        // application/octet-stream and other generic types: the extension.
        $extension = strtolower(pathinfo((string)$fileName, PATHINFO_EXTENSION));
        if ($extension !== '') {
            foreach (self::EXTENSIONS as $category => $extensions) {
                if (in_array($extension, $extensions, true)) {
                    return $category;
                }
            }
        }

        return self::OTHER;
    }

    public static function label(string $category): string
    {
        return match ($category) {
            self::IMAGE => Yii::t('CommunityInsightsModule.base', 'Images'),
            self::VIDEO => Yii::t('CommunityInsightsModule.base', 'Videos'),
            self::AUDIO => Yii::t('CommunityInsightsModule.base', 'Audio'),
            self::PDF => Yii::t('CommunityInsightsModule.base', 'PDF'),
            self::DOCUMENT => Yii::t('CommunityInsightsModule.base', 'Office documents'),
            self::ARCHIVE => Yii::t('CommunityInsightsModule.base', 'Archives'),
            self::TEXT => Yii::t('CommunityInsightsModule.base', 'Text'),
            self::OTHER => Yii::t('CommunityInsightsModule.base', 'Other'),
            default => $category,
        };
    }
}
