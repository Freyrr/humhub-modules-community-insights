<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace communityInsights\unit;

use Codeception\Test\Unit;
use humhub\modules\communityInsights\services\FileCategory;

class FileCategoryTest extends Unit
{
    /**
     * @dataProvider files
     */
    public function testCategory(?string $mime, ?string $name, string $expected): void
    {
        $this->assertSame($expected, FileCategory::of($mime, $name));
    }

    public static function files(): array
    {
        return [
            ['image/jpeg', 'a.jpg', FileCategory::IMAGE],
            ['image/svg+xml', 'a.svg', FileCategory::IMAGE],
            ['IMAGE/PNG; charset=binary', null, FileCategory::IMAGE],
            ['video/mp4', 'a.mp4', FileCategory::VIDEO],
            ['audio/mpeg', 'a.mp3', FileCategory::AUDIO],
            ['application/pdf', 'a.pdf', FileCategory::PDF],
            ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'a.docx', FileCategory::DOCUMENT],
            ['application/vnd.oasis.opendocument.spreadsheet', 'a.ods', FileCategory::DOCUMENT],
            ['application/vnd.ms-excel', 'a.xls', FileCategory::DOCUMENT],
            ['text/csv', 'a.csv', FileCategory::DOCUMENT],
            ['application/zip', 'a.zip', FileCategory::ARCHIVE],
            ['text/plain', 'a.txt', FileCategory::TEXT],
            // Generic MIME types: the extension decides.
            ['application/octet-stream', 'photo.HEIC', FileCategory::IMAGE],
            ['application/octet-stream', 'report.docx', FileCategory::DOCUMENT],
            [null, 'clip.mov', FileCategory::VIDEO],
            ['application/octet-stream', 'data.bin', FileCategory::OTHER],
            ['', '', FileCategory::OTHER],
        ];
    }

    public function testEveryCategoryHasALabel(): void
    {
        foreach (FileCategory::ALL as $category) {
            $this->assertNotSame($category, FileCategory::label($category));
        }
    }
}
