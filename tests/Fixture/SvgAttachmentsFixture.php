<?php
declare(strict_types=1);

namespace Uskur\Attachments\Test\Fixture;

class SvgAttachmentsFixture extends AttachmentsFixture
{
    public function init(): void
    {
        $this->records[] = [
            'id' => '77777777-7777-4777-8777-777777777777',
            'model' => 'Owners',
            'foreign_key' => '33333333-3333-4333-8333-333333333333',
            'filename' => 'logo.svg',
            'filetype' => 'image/svg+xml',
            'size' => 135,
            'md5' => '0fca2615f53ee362a0f98f006f566101',
            'sequence' => 2,
            'created' => '2026-01-01 12:00:00',
        ];
        parent::init();
    }
}
