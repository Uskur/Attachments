<?php
declare(strict_types=1);

namespace Uskur\Attachments\Test\Fixture;

use Cake\TestSuite\Fixture\TestFixture;

class PreviewAttachmentsFixture extends TestFixture
{
    public const IMAGE = '15555555-5555-4555-8555-555555555554';
    public const VIDEO = '15555555-5555-4555-8555-555555555555';
    public const CORRUPT = '15555555-5555-4555-8555-555555555556';
    public const AUDIO_ONLY = '15555555-5555-4555-8555-555555555557';

    public string $table = 'attachments';

    public function init(): void
    {
        $this->records = [];
        foreach (self::media() as $id => [$filename, $mime, $bytes]) {
            $this->records[] = [
                'id' => $id,
                'model' => 'Owners',
                'foreign_key' => '33333333-3333-4333-8333-333333333333',
                'filename' => $filename,
                'filetype' => $mime,
                'size' => strlen($bytes),
                'md5' => md5($bytes),
                'sequence' => count($this->records) + 1,
                'created' => '2026-01-01 12:00:00',
            ];
        }
        parent::init();
    }

    public static function media(): array
    {
        return [
            self::IMAGE => ['image.png', 'image/png', base64_decode(
                'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQImWNgYGAAAAAEAAGjChXjAAAAAElFTkSuQmCC',
            )],
            self::VIDEO => ['clip.mp4', 'video/mp4', file_get_contents(__DIR__ . '/media/frame.mp4')],
            self::CORRUPT => ['broken.mp4', 'video/mp4', 'Corrupt MP4'],
            self::AUDIO_ONLY => ['audio-only.mp4', 'video/mp4', file_get_contents(__DIR__ . '/media/audio-only.mp4')],
        ];
    }
}
