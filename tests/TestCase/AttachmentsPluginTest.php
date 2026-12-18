<?php
declare(strict_types=1);

namespace Uskur\Attachments\Test\TestCase;

use Cake\Core\Configure;
use Cake\TestSuite\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Uskur\Attachments\AttachmentsPlugin;

class AttachmentsPluginTest extends TestCase
{
    private const S3 = [
        'ATTACHMENT_S3_ENDPOINT' => 'https://s3.example.org',
        'ATTACHMENT_S3_REGION' => 'test-region',
        'ATTACHMENT_S3_BUCKET' => 'test-bucket',
        'ATTACHMENT_S3_KEY' => 'test-key',
        'ATTACHMENT_S3_SECRET' => 'test-secret',
    ];

    public function testLocalModeOverridesPreviouslyLoadedStorage(): void
    {
        Configure::write('Attachment.storage', 's3');
        Configure::write('Attachment.s3-endpoint', 'https://old.example.org');
        $this->bootstrapStorage(['ATTACHMENT_STORAGE' => 'local']);

        $this->assertSame('local', Configure::read('Attachment.storage'));
        $this->assertSame(sys_get_temp_dir(), Configure::read('Attachment.path'));
        $this->assertFalse(Configure::read('Attachment.s3-endpoint'));
    }

    public function testS3ModeLoadsAllSettings(): void
    {
        $this->bootstrapStorage(['ATTACHMENT_STORAGE' => 's3'] + self::S3);

        $this->assertSame('s3', Configure::read('Attachment.storage'));
        $this->assertSame('https://s3.example.org', Configure::read('Attachment.s3-endpoint'));
        $this->assertSame('test-region', Configure::read('Attachment.s3-region'));
        $this->assertSame('test-bucket', Configure::read('Attachment.s3-bucket'));
        $this->assertSame('test-key', Configure::read('Attachment.s3-key'));
        $this->assertSame('test-secret', Configure::read('Attachment.s3-secret'));
    }

    #[DataProvider('invalidSettings')]
    public function testInvalidSettingsFailAtBootstrap(array $settings, string $field): void
    {
        Configure::write('Attachment.storage', 'local');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($field);
        $this->bootstrapStorage($settings);
    }

    public static function invalidSettings(): array
    {
        $local = ['ATTACHMENT_STORAGE' => 'local'];
        $s3 = ['ATTACHMENT_STORAGE' => 's3'];
        $cases = [
            'missing mode' => [[], 'ATTACHMENT_STORAGE'],
            'endpoint without mode' => [self::S3, 'ATTACHMENT_STORAGE'],
            'invalid mode' => [['ATTACHMENT_STORAGE' => 'other'], 'ATTACHMENT_STORAGE'],
            'relative path' => [$local + ['ATTACHMENT_PATH' => 'files'], 'ATTACHMENT_PATH'],
            'empty path' => [$s3 + ['ATTACHMENT_PATH' => ''] + self::S3, 'ATTACHMENT_PATH'],
            'no S3 settings' => [$s3, 'ATTACHMENT_S3_ENDPOINT'],
            'invalid endpoint' => [
                $s3 + ['ATTACHMENT_S3_ENDPOINT' => 'ftp://s3.example.org'] + self::S3,
                'ATTACHMENT_S3_ENDPOINT',
            ],
        ];
        foreach (self::S3 as $name => $value) {
            $cases['missing ' . $name] = [$s3 + array_diff_key(self::S3, [$name => true]), $name];
            $cases['local with ' . $name] = [$local + [$name => $value], 'ATTACHMENT_STORAGE'];
        }

        return $cases;
    }

    private function bootstrapStorage(array $settings): void
    {
        $server = $_SERVER;
        $environment = $_ENV;
        $original = [];
        try {
            foreach (['ATTACHMENT_STORAGE', 'ATTACHMENT_PATH', ...array_keys(self::S3)] as $key) {
                $original[$key] = getenv($key);
                putenv($key);
                unset($_SERVER[$key], $_ENV[$key]);
            }
            $_SERVER += $settings + ['ATTACHMENT_PATH' => sys_get_temp_dir()];
            $this->loadPlugins([AttachmentsPlugin::class]);
        } finally {
            $_SERVER = $server;
            $_ENV = $environment;
            foreach ($original as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
        }
    }
}
