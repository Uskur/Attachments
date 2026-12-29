<?php
declare(strict_types=1);

namespace Uskur\Attachments\Test\TestCase\Controller;

use Cake\Core\Configure;
use Cake\Http\Exception\NotImplementedException;
use Cake\Http\Exception\UnprocessableContentException;
use Cake\Http\Response;
use Cake\Http\ServerRequest;
use Cake\TestSuite\TestCase;
use Uskur\Attachments\Controller\AttachmentsController;
use Uskur\Attachments\Test\Fixture\OwnersFixture;
use Uskur\Attachments\Test\Fixture\PreviewAttachmentsFixture;

class AttachmentsPreviewTest extends TestCase
{
    public array $fixtures = [OwnersFixture::class, PreviewAttachmentsFixture::class];

    private mixed $originalStorage;
    private string $storage;
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalStorage = Configure::read('Attachment');
        $this->storage = sys_get_temp_dir() . '/attachment-preview-test-' . bin2hex(random_bytes(8));
        Configure::write('Attachment.path', $this->storage);
        Configure::write('Attachment.s3-endpoint', false);
        foreach (PreviewAttachmentsFixture::media() as $id => [, , $bytes]) {
            $hash = md5($bytes);
            $directory = $this->storage . DS . substr($hash, 0, 2);
            if (!is_dir($directory)) {
                mkdir($directory, 0700, true);
            }
            $this->files[$id] = $directory . DS . $hash;
            file_put_contents($this->files[$id], $bytes);
            $this->assertFileDoesNotExist($this->cacheFile($id));
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $id => $path) {
            if (is_file($path)) {
                unlink($path);
            }
            if (is_file($this->cacheFile($id))) {
                unlink($this->cacheFile($id));
            }
        }
        foreach (array_unique(array_map('dirname', $this->files)) as $directory) {
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
        rmdir($this->storage);
        Configure::write('Attachment', $this->originalStorage);
        parent::tearDown();
    }

    public function testShortMp4PreviewIsResizedAndServedFromCache(): void
    {
        $this->requireFfmpeg();
        $id = PreviewAttachmentsFixture::VIDEO;
        $response = $this->preview($id);
        $bytes = (string)$response->getBody();
        $image = getimagesizefromstring($bytes);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('image/jpeg', $response->getHeaderLine('Content-Type'));
        $this->assertSame([16, 16, IMAGETYPE_JPEG], array_slice($image, 0, 3));
        $this->assertFileExists($this->cacheFile($id));

        unlink($this->files[$id]);
        $this->withoutFfmpeg(function () use ($bytes, $id): void {
            $this->assertSame($bytes, (string)$this->preview($id)->getBody());
        });
    }

    public function testMissingDecoderDoesNotResolveSourceOrCreateCacheEntry(): void
    {
        $id = PreviewAttachmentsFixture::VIDEO;
        $videoPath = $this->files[$id];
        $videoDirectory = dirname($videoPath);
        unlink($videoPath);
        rmdir($videoDirectory);

        try {
            $this->expectException(NotImplementedException::class);
            $this->expectExceptionCode(501);
            $this->withoutFfmpeg(fn() => $this->preview($id));
        } finally {
            $this->assertDirectoryDoesNotExist($videoDirectory);
            $this->assertFileDoesNotExist($this->cacheFile($id));
        }
    }

    public function testMp4WithoutDecodableVideoDoesNotCreateCacheEntry(): void
    {
        $this->requireFfmpeg();
        foreach ([PreviewAttachmentsFixture::CORRUPT, PreviewAttachmentsFixture::AUDIO_ONLY] as $id) {
            try {
                $this->preview($id);
                $this->fail('An MP4 without a decodable frame cannot produce an image.');
            } catch (UnprocessableContentException $exception) {
                $this->assertSame(422, $exception->getCode());
            }
            $this->assertFileDoesNotExist($this->cacheFile($id));
        }
    }

    public function testExistingImagePreviewKeepsPngFormat(): void
    {
        $response = $this->preview(PreviewAttachmentsFixture::IMAGE);
        $this->assertSame('image/png', $response->getHeaderLine('Content-Type'));
        $this->assertSame(IMAGETYPE_PNG, getimagesizefromstring((string)$response->getBody())[2]);
    }

    private function preview(string $id): Response
    {
        $request = new ServerRequest([
            'environment' => ['REQUEST_METHOD' => 'GET', 'HTTP_ACCEPT' => 'image/jpeg'],
            'params' => ['plugin' => 'Uskur/Attachments', 'controller' => 'Attachments', 'action' => 'image'],
            'query' => ['w' => 16, 'h' => 16, 'c' => 1],
        ]);

        return (new AttachmentsController($request))->image($id);
    }

    private function cacheFile(string $id): string
    {
        return CACHE . 'image' . DS . md5($id . 'w16h16c1meqfcfffffftype2');
    }

    private function withoutFfmpeg(callable $test): void
    {
        $path = getenv('PATH');
        putenv('PATH=' . $this->storage);
        try {
            $test();
        } finally {
            putenv($path === false ? 'PATH' : 'PATH=' . $path);
        }
    }

    private function requireFfmpeg(): void
    {
        foreach (explode(PATH_SEPARATOR, (string)getenv('PATH')) as $directory) {
            if (is_executable($directory . DS . 'ffmpeg')) {
                return;
            }
        }
        $this->markTestSkipped('FFmpeg is optional and is unavailable in this environment.');
    }
}
