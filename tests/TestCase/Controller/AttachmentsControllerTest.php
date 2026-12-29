<?php
declare(strict_types=1);

namespace Uskur\Attachments\Test\TestCase\Controller;

use Cake\Core\Configure;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Uskur\Attachments\Test\Fixture\OwnersFixture;
use Uskur\Attachments\Test\Fixture\SvgAttachmentsFixture;
use Uskur\Attachments\Test\TestApp\Application;

class AttachmentsControllerTest extends TestCase
{
    use IntegrationTestTrait;

    private const SVG_ID = '77777777-7777-4777-8777-777777777777';

    private const SVG_HASH = '0fca2615f53ee362a0f98f006f566101';

    public array $fixtures = [OwnersFixture::class, SvgAttachmentsFixture::class];

    private string $storagePath;

    private string $svg;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configApplication(Application::class, [dirname(__DIR__, 3) . '/config']);
        $this->storagePath = sys_get_temp_dir() . '/attachment-controller-test-' . bin2hex(random_bytes(8));
        mkdir($this->storagePath);
        Configure::write('Attachment.storage', 'local');
        Configure::write('Attachment.path', $this->storagePath);
        $this->svg = '<svg xmlns="http://www.w3.org/2000/svg" width="120" height="60">'
            . '<rect width="120" height="60" fill="#336699"/></svg>';
        $directory = $this->storagePath . DS . substr(self::SVG_HASH, 0, 2);
        mkdir($directory);
        file_put_contents($directory . DS . self::SVG_HASH, $this->svg);
    }

    protected function tearDown(): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->storagePath, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->storagePath);
        parent::tearDown();
    }

    public function testImageStreamsSvgWithoutRasterizingIt(): void
    {
        $this->get('/attachments/image/' . self::SVG_ID . '?w=240&h=150');

        $this->assertResponseOk();
        $this->assertContentType('image/svg+xml');
        $this->assertSame($this->svg, (string)$this->_response->getBody());
        $this->assertSame('nosniff', $this->_response->getHeaderLine('X-Content-Type-Options'));
        $this->assertStringContainsString(
            'sandbox',
            $this->_response->getHeaderLine('Content-Security-Policy'),
        );
    }
}
