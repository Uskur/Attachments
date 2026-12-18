<?php
declare(strict_types=1);

namespace Uskur\Attachments;

use Cake\Core\BasePlugin;
use Cake\Core\Configure;
use Cake\Core\PluginApplicationInterface;
use RuntimeException;

class AttachmentsPlugin extends BasePlugin
{
    /**
     * Validate the selected storage before any attachment operations.
     *
     * @param \Cake\Core\PluginApplicationInterface $app Host application.
     * @return void
     */
    public function bootstrap(PluginApplicationInterface $app): void
    {
        parent::bootstrap($app);

        $storage = Configure::read('Attachment.storage');
        if (!in_array($storage, ['local', 's3'], true)) {
            throw new RuntimeException('ATTACHMENT_STORAGE must be local or s3.');
        }

        $path = (string)Configure::read('Attachment.path');
        if (!str_starts_with($path, '/') || str_contains($path, "\0")) {
            throw new RuntimeException('ATTACHMENT_PATH must be an absolute local directory.');
        }

        $values = [];
        foreach (['endpoint', 'region', 'bucket', 'key', 'secret'] as $field) {
            $values[$field] = (string)Configure::read('Attachment.s3-' . $field);
        }
        if ($storage === 'local') {
            if (array_filter($values, 'strlen')) {
                throw new RuntimeException('Remove ATTACHMENT_S3_* settings when ATTACHMENT_STORAGE is local.');
            }

            return;
        }

        $endpoint = $values['endpoint'];
        if (
            !filter_var($endpoint, FILTER_VALIDATE_URL)
            || !in_array(parse_url($endpoint, PHP_URL_SCHEME), ['http', 'https'], true)
            || parse_url($endpoint, PHP_URL_USER) !== null
            || parse_url($endpoint, PHP_URL_PASS) !== null
        ) {
            throw new RuntimeException('A valid ATTACHMENT_S3_ENDPOINT is required.');
        }
        foreach ($values as $field => $value) {
            if (trim($value) === '') {
                throw new RuntimeException('ATTACHMENT_S3_' . strtoupper($field) . ' is required.');
            }
        }
    }
}
