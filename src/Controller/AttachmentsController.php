<?php
declare(strict_types=1);

namespace Uskur\Attachments\Controller;

use Cake\Http\Exception\HttpException;
use Cake\Http\Exception\NotImplementedException;
use Cake\Http\Exception\UnprocessableContentException;
use Cake\Http\Response;
use Cake\Log\Log;
use Cake\ORM\TableRegistry;
use FilesystemIterator;
use Gumlet\ImageResize;
use Imagick;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;
use Throwable;
use Uskur\Attachments\Model\Entity\Attachment;

/**
 * Attachments Controller
 *
 * @property \Uskur\Attachments\Model\Table\AttachmentsTable $Attachments
 */
class AttachmentsController extends AppController
{
    private const EDIT_FIELDS = ['filename', 'details', 'tags'];
    private const DETAIL_FIELDS = ['title', 'description', 'link'];

    /**
     * Add method
     *
     * @param string|null $model Model alias.
     * @param string|null $fk Foreign key value.
     * @return \Cake\Http\Response|void Redirects on successful add, renders view otherwise.
     */
    public function add($model = null, $fk = null)
    {
        $this->request->allowMethod(['post']);
        $attachment = $this->Attachments->newEmptyEntity();
        $files = [];
        if ($this->request->is('post')) {
            if (is_null($fk)) {
                $fk = $this->request->getData('fk');
            }
            if (is_null($model)) {
                $model = $this->request->getData('model');
            }
            $model = str_replace('-', '/', $model);
            $Model = $this->Attachments->getOwnerTable($model);
            $entity = $Model->get($fk);
            $this->Attachments->getConnection()->transactional(function () use ($entity, &$attachment, &$files): void {
                if ($this->request->getData('files')) {
                    if (!is_array($this->request->getData('files'))) {
                        throw new UnprocessableContentException('Invalid upload data.');
                    }
                    foreach ($this->request->getData('files') as $file) {
                        if (!$file instanceof UploadedFileInterface) {
                            throw new UnprocessableContentException('Invalid upload data.');
                        }
                        $attachment = $this->Attachments->addUpload($entity, $file);
                        if (!$attachment) {
                            throw new UnprocessableContentException('The attachment could not be saved.');
                        }
                        if ($attachment) {
                            $files[] = [
                                'id' => $attachment->id,
                                'name' => $attachment->filename,
                                'size' => $attachment->size,
                                'type' => $attachment->filetype,
                            ];
                        }
                    }
                } else {
                    $file = $this->request->getData('file');
                    if (!$file instanceof UploadedFileInterface) {
                        throw new UnprocessableContentException('Invalid upload data.');
                    }
                    $attachment = $this->Attachments->addUpload($entity, $file);
                    if (!$attachment) {
                        throw new UnprocessableContentException('The attachment could not be saved.');
                    }
                    if ($attachment) {
                        $files[] = [
                            'id' => $attachment->id,
                            'name' => $attachment->filename,
                            'size' => $attachment->size,
                            'type' => $attachment->filetype,
                        ];
                    }
                }
            });
        }
        $this->set(compact('attachment', 'files'));
        $this->viewBuilder()->setOption('serialize', ['attachment', 'files']);

        if ($this->request->getParam('_ext') === 'json') {
            return null;
        }

        return $this->redirect($this->referer());
    }

    /**
     * Edit method
     *
     * @param string|null $id Attachment id.
     * @return \Cake\Http\Response|void Redirects on successful edit, renders view otherwise.
     * @throws \Cake\Http\Exception\NotFoundException When record not found.
     */
    public function edit($id = null)
    {
        $this->request->allowMethod(['get', 'post', 'patch', 'put']);
        $attachment = $this->Attachments->get($id, contain: []);
        if ($this->request->is(['patch', 'post', 'put'])) {
            $attachment = $this->Attachments->patchEntity($attachment, $this->request->getData(), ['fields' => self::EDIT_FIELDS, 'associated' => []]);
            if ($this->Attachments->save($attachment)) {
                $this->Flash->success(__('The attachment has been saved.'));

                return $this->redirect($this->referer());
            } else {
                $this->Flash->error(__('The attachment could not be saved. Please, try again.'));
            }
        }
        $this->set(compact('attachment'));
        $this->viewBuilder()->setOption('serialize', ['attachment']);
    }

    /**
     * Delete method
     *
     * @param string|null $id Attachment id.
     * @return \Cake\Http\Response|null Redirects to index.
     * @throws \Cake\Datasource\Exception\RecordNotFoundException When record not found.
     */
    public function delete($id = null)
    {
        $this->request->allowMethod(['post', 'delete']);
        $attachment = $this->Attachments->get($id);
        if ($this->Attachments->delete($attachment)) {
            if ($this->request->is('ajax') || $this->request->getParam('_ext') === 'json') {
                return $this->response->withType('application/json')->withStringBody(json_encode(['success' => true]));
            }
            if (!$this->request->is('ajax')) {
                $this->Flash->success(__('The attachment has been deleted.'));
            }
        } else {
            if ($this->request->is('ajax') || $this->request->getParam('_ext') === 'json') {
                throw new UnprocessableContentException('The attachment could not be deleted.');
            }
            if (!$this->request->is('ajax')) {
                $this->Flash->error(__('The attachment could not be deleted. Please, try again.'));
            }
        }

        return $this->redirect($this->referer());
    }

    /**
     * w: width
     * h: height
     * c: crop
     * m: mode
     * e: enlarge
     * q: quality
     * fc: fill-color (hex, without #)
     *
     * @param string $id Attachment ID.
     * @return \Cake\Http\Response|null
     * @throws \Gumlet\ImageResizeException
     */
    public function image($id)
    {
        $this->request->allowMethod(['get', 'head']);
        //handle options
        $validOptions = ['w', 'h', 'c', 'm', 'e', 'q', 'fc'];
        $options = [];
        foreach ($validOptions as $option) {
            if ($this->request->getQuery($option)) {
                //validate quality
                if (
                    $option == 'q' && (
                    !is_numeric($this->request->getQuery($option)) ||
                    $this->request->getQuery($option) > 100) ||
                    $this->request->getQuery($option) < 0
                ) {
                    throw new \Exception('Invalid quality parameter.');
                }
                //validate height and width
                if (
                    ($option == 'w' || $option == 'h') && (
                    !is_numeric($this->request->getQuery($option)) ||
                    $this->request->getQuery($option) < 0
                    )
                ) {
                    throw new \Exception('Invalid height/width parameter.');
                }
                //validate crop and enlarge
                if (
                    ($option == 'c' || $option == 'e') && (
                        $this->request->getQuery($option) != 0 &&
                        $this->request->getQuery($option) != 1
                    )
                ) {
                    throw new \Exception('Invalid crop/enlarge parameter.');
                }
                //validate mode
                if ($option == 'm' && $this->request->getQuery($option) != 'fill') {
                    throw new \Exception('Invalid mode parameter.');
                }
                //validate fill color
                if ($option == 'fc' && !preg_match('/^[a-f0-9]{6}$/i', $this->request->getQuery($option))) {
                    throw new \Exception('Invalid fill color parameter.');
                }

                $value = $this->request->getQuery($option);
                if (in_array($option, ['w', 'h', 'c', 'e', 'q'], true)) {
                    $value = (int)$value;
                }

                $options[$option] = $value;
            } elseif ($option == 'fc') {
                // Default fill color to white.
                $options['fc'] = 'ffffff';
            } else {
                $options[$option] = null;
            }
        }

        //handle output type
        $options['type'] = IMAGETYPE_JPEG;
        //serve webp if the browser accepts
        if ($this->request->accepts('image/webp') && defined('IMAGETYPE_WEBP')) {
            $options['type'] = IMAGETYPE_WEBP;
        }
        $cacheFolder = CACHE . 'image';
        $cacheKey = implode('', array_map(
            function ($v, $k) {
                return "$k$v";
            },
            $options,
            array_keys($options),
        ));
        $cacheFile = $cacheFolder . DS . md5($id . $cacheKey);
        if (!file_exists($cacheFile)) {
            if (!is_dir($cacheFolder) && !@mkdir($cacheFolder) && !is_dir($cacheFolder)) {
                throw new RuntimeException('The image cache directory could not be created.');
            }
            $attachment = $this->Attachments->get($id);
            if ($attachment->filetype === 'image/svg+xml') {
                if (!file_exists($attachment->path)) {
                    throw new \Exception("File {$attachment->path} cannot be read.");
                }

                return $this->serveSvg($attachment);
            }
            $videoPreview = $attachment->filetype === 'video/mp4';
            $temporaryDirectory = null;
            $tempImage = null;
            $stagedPreview = null;
            try {
                [$imagePath, $temporaryDirectory] = $this->previewImageSource($attachment);
                if ($attachment->filetype === 'image/gif') {
                    $this->resizeGif($imagePath, $cacheFile, $options);
                } else {
                    $image = new ImageResize($imagePath);
                    if ($options['m'] == 'fill') {
                        //resize and temporarily save
                        $image->resizeToBestFit($options['w'], $options['h'], $options['e']);
                        $tempImage = tempnam(TMP, 'attachment-preview-');
                        if ($tempImage === false) {
                            throw new RuntimeException('A preview staging file could not be created.');
                        }
                        $image->save($tempImage, IMAGETYPE_JPEG);

                        $image = new ImageResize($imagePath);
                        $image->resize($options['w'], $options['h'], true);
                        $image->addFilter(function ($imageDesc) use ($options, $tempImage): void {
                            [$r, $g, $b] = sscanf($options['fc'], '%02x%02x%02x');
                            $backgroundColor = imagecolorallocate($imageDesc, $r, $g, $b);
                            imagefilledrectangle($imageDesc, 0, 0, $options['w'], $options['h'], $backgroundColor);

                            $resizedImage = imagecreatefromjpeg($tempImage);
                            $imageHeight = imagesy($resizedImage);
                            $imageWidth = imagesx($resizedImage);
                            $destinationY = 0;
                            //position resized image
                            if ($options['h'] > $imageHeight) {
                                $destinationY = (int)(($options['h'] - $imageHeight) / 2);
                            }
                            $destinationX = 0;
                            if ($options['w'] > $imageWidth) {
                                $destinationX = (int)(($options['w'] - $imageWidth) / 2);
                            }
                            imagecopy(
                                $imageDesc,
                                $resizedImage,
                                $destinationX,
                                $destinationY,
                                0,
                                0,
                                $imageWidth,
                                $imageHeight,
                            );
                            imagedestroy($resizedImage);
                            //delete temp image
                            unlink($tempImage);
                        });
                    } elseif ($options['w'] && $options['h'] && $options['c']) {
                        $image->crop($options['w'], $options['h'], $options['e']);
                    } elseif ($options['w'] && $options['h']) {
                        $image->resizeToBestFit($options['w'], $options['h'], $options['e']);
                    } elseif ($options['h']) {
                        $image->resizeToHeight($options['h'], $options['e']);
                    } elseif ($options['w']) {
                        $image->resizeToWidth($options['w'], $options['e']);
                    }

                    //preserve PNG for transparency
                    if ($attachment->filetype == 'image/png' && $options['type'] != IMAGETYPE_WEBP) {
                        $options['type'] = IMAGETYPE_PNG;
                        //modify quality imagejpeg to imagepng
                        if (!is_null($options['q'])) {
                            $options['q'] = (int)round((100 - $options['q']) / 10);
                        }
                    }
                    if ($videoPreview) {
                        $stagedPreview = tempnam($cacheFolder, 'mp4-preview-');
                        if ($stagedPreview === false) {
                            throw new RuntimeException('An MP4 preview staging file could not be created.');
                        }
                    }
                    $image->save($stagedPreview ?? $cacheFile, $options['type'], $options['q']);
                    if ($videoPreview) {
                        if (!filesize($stagedPreview) || !rename($stagedPreview, $cacheFile)) {
                            throw new RuntimeException('The MP4 preview could not be cached.');
                        }
                        Log::info('MP4 preview generated.', ['attachment_id' => $id]);
                    }
                }
            } catch (Throwable $exception) {
                if ($videoPreview) {
                    Log::warning('MP4 preview generation failed.', [
                        'attachment_id' => $id,
                        'error_code' => $exception->getCode(),
                    ]);
                }
                throw $exception;
            } finally {
                if (is_string($stagedPreview) && is_file($stagedPreview)) {
                    unlink($stagedPreview);
                }
                if ($tempImage !== null && $tempImage !== false && is_file($tempImage)) {
                    unlink($tempImage);
                }
                if ($temporaryDirectory !== null) {
                    $this->removeDirectory($temporaryDirectory);
                }
            }
        }
        return $this->serveCachedImage($cacheFile, $attachment ?? null);
    }

    /**
     * Resize every frame of a GIF while preserving its animation metadata.
     *
     * @param string $imagePath Source GIF path.
     * @param string $cacheFile Destination cache path.
     * @param array<string, mixed> $options Resize options.
     * @return void
     */
    private function resizeGif(string $imagePath, string $cacheFile, array $options): void
    {
        $temporaryFile = tempnam(dirname($cacheFile), 'animated-gif-');
        if ($temporaryFile === false) {
            throw new RuntimeException('A temporary GIF cache file could not be created.');
        }
        $image = new Imagick($imagePath);
        $image->setFirstIterator();
        $iterations = $image->getImageIterations();
        $frames = $image->coalesceImages();

        try {
            foreach ($frames as $frame) {
                $delay = $frame->getImageDelay();
                $dispose = $frame->getImageDispose();

                $this->resizeGifFrame($frame, $options);

                $frame->setImageDelay($delay);
                $frame->setImageDispose($dispose);
                $frame->setImagePage($frame->getImageWidth(), $frame->getImageHeight(), 0, 0);
                $frame->setImageFormat('gif');
                if ($options['q'] !== null) {
                    $frame->setImageCompressionQuality($options['q']);
                }
            }

            $optimized = $frames->optimizeImageLayers();
            try {
                $optimized->setFirstIterator();
                $optimized->setImageIterations($iterations);
                if (!$optimized->writeImages($temporaryFile, true)) {
                    throw new RuntimeException('The resized GIF could not be written.');
                }
                if (!rename($temporaryFile, $cacheFile)) {
                    throw new RuntimeException('The resized GIF could not be cached.');
                }
            } finally {
                $optimized->clear();
                $optimized->destroy();
            }
        } finally {
            $frames->clear();
            $frames->destroy();
            $image->clear();
            $image->destroy();
            if (is_file($temporaryFile)) {
                unlink($temporaryFile);
            }
        }
    }

    /**
     * Apply the requested resize operation to one coalesced GIF frame.
     *
     * @param \Imagick $frame GIF frame.
     * @param array<string, mixed> $options Resize options.
     * @return void
     */
    private function resizeGifFrame(Imagick $frame, array $options): void
    {
        $sourceWidth = $frame->getImageWidth();
        $sourceHeight = $frame->getImageHeight();
        $width = $options['w'];
        $height = $options['h'];
        $allowEnlarge = (bool)$options['e'];

        if ($options['m'] === 'fill' && $width && $height) {
            [$resizedWidth, $resizedHeight] = $this->bestFitDimensions(
                $sourceWidth,
                $sourceHeight,
                $width,
                $height,
                $allowEnlarge,
            );
            $this->resizeImagickFrame($frame, $resizedWidth, $resizedHeight);
            $frame->setImageBackgroundColor('#' . $options['fc']);
            $frame->extentImage(
                $width,
                $height,
                (int)round(($resizedWidth - $width) / 2),
                (int)round(($resizedHeight - $height) / 2),
            );
            $frame->setImageAlphaChannel(Imagick::ALPHACHANNEL_REMOVE);

            return;
        }

        if ($width && $height && $options['c']) {
            if (!$allowEnlarge) {
                $width = min($width, $sourceWidth);
                $height = min($height, $sourceHeight);
            }
            $scale = max($width / $sourceWidth, $height / $sourceHeight);
            $resizedWidth = max(1, (int)round($sourceWidth * $scale));
            $resizedHeight = max(1, (int)round($sourceHeight * $scale));
            $this->resizeImagickFrame($frame, $resizedWidth, $resizedHeight);
            $frame->cropImage(
                $width,
                $height,
                (int)round(($resizedWidth - $width) / 2),
                (int)round(($resizedHeight - $height) / 2),
            );

            return;
        }

        if ($width && $height) {
            [$width, $height] = $this->bestFitDimensions(
                $sourceWidth,
                $sourceHeight,
                $width,
                $height,
                $allowEnlarge,
            );
        } elseif ($height) {
            $scale = $height / $sourceHeight;
            if (!$allowEnlarge) {
                $scale = min(1, $scale);
            }
            $width = max(1, (int)round($sourceWidth * $scale));
            $height = max(1, (int)round($sourceHeight * $scale));
        } elseif ($width) {
            $scale = $width / $sourceWidth;
            if (!$allowEnlarge) {
                $scale = min(1, $scale);
            }
            $width = max(1, (int)round($sourceWidth * $scale));
            $height = max(1, (int)round($sourceHeight * $scale));
        } else {
            return;
        }

        $this->resizeImagickFrame($frame, $width, $height);
    }

    /**
     * Calculate dimensions that fit inside a bounding box.
     *
     * @param int $sourceWidth Source width.
     * @param int $sourceHeight Source height.
     * @param int $maximumWidth Maximum width.
     * @param int $maximumHeight Maximum height.
     * @param bool $allowEnlarge Whether enlarging is allowed.
     * @return array{0: int, 1: int}
     */
    private function bestFitDimensions(
        int $sourceWidth,
        int $sourceHeight,
        int $maximumWidth,
        int $maximumHeight,
        bool $allowEnlarge,
    ): array {
        $scale = min($maximumWidth / $sourceWidth, $maximumHeight / $sourceHeight);
        if (!$allowEnlarge) {
            $scale = min(1, $scale);
        }

        return [
            max(1, (int)round($sourceWidth * $scale)),
            max(1, (int)round($sourceHeight * $scale)),
        ];
    }

    /**
     * Resize one GIF frame when its dimensions need to change.
     *
     * @param \Imagick $frame GIF frame.
     * @param int $width Destination width.
     * @param int $height Destination height.
     * @return void
     */
    private function resizeImagickFrame(Imagick $frame, int $width, int $height): void
    {
        if ($frame->getImageWidth() === $width && $frame->getImageHeight() === $height) {
            return;
        }

        $frame->resizeImage($width, $height, Imagick::FILTER_LANCZOS, 1);
    }

    /**
     * Build the response for a cached image variant.
     *
     * @param string $cacheFile Cached image path.
     * @param \Uskur\Attachments\Model\Entity\Attachment|null $attachment Attachment, when loaded.
     * @return \Cake\Http\Response
     */
    private function serveCachedImage(
        string $cacheFile,
        ?Attachment $attachment,
    ): Response {
        if (!file_exists($cacheFile)) {
            throw new \Exception("File {$cacheFile} cannot be read.");
        }
        $cacheMime = mime_content_type($cacheFile);
        $cacheMTime = filemtime($cacheFile);
        if ($cacheMime === false || $cacheMTime === false) {
            throw new \Exception("File {$cacheFile} cannot be read.");
        }
        $response = $this->response->withFile(
            $cacheFile,
            ['download' => false, 'name' => $attachment?->filename],
        )
            ->withVary('Accept')
            ->withType($cacheMime)
            ->withCache('-1 minute', '+6 month')
            ->withExpires('+6 month')
            ->withMustRevalidate(false)
            ->withModified($cacheMTime);

        if ($cacheMime === 'image/webp') {
            $response = $response->withSharable(false);
        }

        if ($response->isNotModified($this->request)) {
            return $response->withNotModified();
        }

        return $response;
    }

    /**
     * Stream an SVG image without rasterizing it.
     *
     * SVG responses are sandboxed so the stored vector remains safe when opened
     * directly as well as when embedded by an image element.
     *
     * @param \Uskur\Attachments\Model\Entity\Attachment $attachment Attachment.
     * @return \Cake\Http\Response
     */
    private function serveSvg(Attachment $attachment): Response
    {
        $lastModified = filemtime($attachment->path);
        if ($lastModified === false) {
            throw new \Exception("File {$attachment->path} cannot be read.");
        }
        $response = $this->response->withFile(
            $attachment->path,
            ['download' => false, 'name' => $attachment->filename],
        )
            ->withType('image/svg+xml')
            ->withHeader(
                'Content-Security-Policy',
                "default-src 'none'; style-src 'unsafe-inline'; img-src data:; sandbox",
            )
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withCache('-1 minute', '+6 month')
            ->withExpires('+6 month')
            ->withMustRevalidate(false)
            ->withModified($lastModified)
            ->withSharable(true);

        if ($response->isNotModified($this->request)) {
            return $response->withNotModified();
        }

        return $response;
    }

    /**
     * Return an image-readable source for an attachment.
     *
     * MP4s use FFmpeg. Documents are rasterized to their first page or slide.
     *
     * @param \Uskur\Attachments\Model\Entity\Attachment $attachment Attachment.
     * @return array{0: string, 1: string|null} Image path and temporary directory.
     */
    private function previewImageSource(Attachment $attachment): array
    {
        $ffmpeg = null;
        if ($attachment->filetype === 'video/mp4') {
            // Resolving the attachment path can download the full video from S3.
            $ffmpeg = $this->findExecutable(['ffmpeg']);
            if ($ffmpeg === null) {
                throw new NotImplementedException('MP4 previews require FFmpeg.');
            }
        }

        $sourcePath = $attachment->path;
        if ($sourcePath === false || !is_file($sourcePath)) {
            throw new \Exception("File {$sourcePath} cannot be read.");
        }
        if (str_starts_with($attachment->filetype, 'image/')) {
            return [$sourcePath, null];
        }
        if (!$attachment->canGeneratePreview()) {
            throw new HttpException('Preview generation is not supported for this file type.', 415);
        }

        $temporaryDirectory = $this->createTemporaryDirectory();
        try {
            $imagePath = $temporaryDirectory . DS . 'preview.jpg';
            if ($ffmpeg !== null) {
                $this->extractVideoFrame($ffmpeg, $sourcePath, $imagePath);

                return [$imagePath, $temporaryDirectory];
            }

            $pdfPath = $sourcePath;
            if ($attachment->filetype !== 'application/pdf') {
                $pdfPath = $this->convertDocument($attachment, $temporaryDirectory);
            }

            $imagick = new Imagick();
            try {
                $imagick->setResolution(300, 300);
                $imagick->readImage($pdfPath . '[0]');
                $imagick->setImageBackgroundColor('white');
                $imagick->setImageFormat('jpg');
                $imagick = $imagick->mergeImageLayers(Imagick::LAYERMETHOD_FLATTEN);
                $imagick->setImageAlphaChannel(Imagick::ALPHACHANNEL_REMOVE);
                $imagick->writeImage($imagePath);
            } finally {
                $imagick->clear();
                $imagick->destroy();
            }

            return [$imagePath, $temporaryDirectory];
        } catch (Throwable $exception) {
            $this->removeDirectory($temporaryDirectory);
            throw $exception;
        }
    }

    /**
     * Extract the first frame of the primary video track from a local MP4.
     */
    private function extractVideoFrame(string $ffmpeg, string $sourcePath, string $imagePath): void
    {
        $this->runProcess([
            $ffmpeg,
            '-nostdin', '-loglevel', 'error',
            '-protocol_whitelist', 'file', '-f', 'mov', '-enable_drefs', '0',
            '-threads', '1', '-max_pixels', '33554432', '-i', $sourcePath,
            '-map', '0:V:0', '-frames:v', '1', '-filter_threads', '1',
            '-vf', "scale=w='min(1920,iw)':h='min(1920,ih)':force_original_aspect_ratio=decrease",
            '-update', '1', $imagePath,
        ], 10, 'FFmpeg', 'MP4 preview generation', 'FFmpeg could not extract an MP4 preview.');

        if (!is_file($imagePath) || (@getimagesize($imagePath)[2] ?? null) !== IMAGETYPE_JPEG) {
            throw new UnprocessableContentException('No MP4 preview frame could be extracted.');
        }
    }

    /**
     * Ask LibreOffice to convert an attachment to PDF.
     *
     * @param \Uskur\Attachments\Model\Entity\Attachment $attachment Attachment.
     * @param string $temporaryDirectory Conversion directory.
     * @return string Generated PDF path.
     */
    private function convertDocument(Attachment $attachment, string $temporaryDirectory): string
    {
        $binary = $this->findExecutable(['libreoffice', 'soffice']);
        if ($binary === null) {
            throw new NotImplementedException('Document previews require LibreOffice.');
        }

        $extension = strtolower((string)$attachment->extension);
        $inputPath = $temporaryDirectory . DS . 'document' . ($extension !== '' ? '.' . $extension : '');
        if (!copy($attachment->path, $inputPath)) {
            throw new UnprocessableContentException('The document could not be prepared for preview.');
        }

        $profileDirectory = $temporaryDirectory . DS . 'libreoffice-profile';
        if (!mkdir($profileDirectory, 0700)) {
            throw new RuntimeException('The LibreOffice profile directory could not be created.');
        }
        $profileUri = 'file://' . str_replace(DIRECTORY_SEPARATOR, '/', $profileDirectory);
        $command = [
            $binary,
            '-env:UserInstallation=' . $profileUri,
            '--headless',
            '--norestore',
            '--nodefault',
            '--nolockcheck',
            '--nofirststartwizard',
            '--convert-to',
            'pdf',
            '--outdir',
            $temporaryDirectory,
            $inputPath,
        ];
        $this->runProcess(
            $command,
            30,
            'LibreOffice',
            'Document preview generation',
            'LibreOffice could not convert this document.',
        );

        $pdfPath = $temporaryDirectory . DS . 'document.pdf';
        if (!is_file($pdfPath)) {
            throw new UnprocessableContentException(
                'LibreOffice does not support this document or could not produce a preview.',
            );
        }

        return $pdfPath;
    }

    /**
     * Run a command with a time limit and without invoking a shell.
     *
     * @param array<string> $command Command and arguments.
     * @param int $timeout Timeout in seconds.
     * @param string $tool Name of the converter.
     * @param string $operation Operation being performed.
     * @param string $failureMessage Message for an unsuccessful exit.
     * @return void
     */
    private function runProcess(
        array $command,
        int $timeout,
        string $tool,
        string $operation,
        string $failureMessage,
    ): void {
        $pipes = [];
        $process = proc_open($command, [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        if (!is_resource($process)) {
            throw new NotImplementedException("{$tool} could not be started.");
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $startedAt = microtime(true);
        $status = proc_get_status($process);
        while ($status['running']) {
            stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            if (microtime(true) - $startedAt >= $timeout) {
                proc_terminate($process, 9);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);
                throw new UnprocessableContentException("{$operation} timed out.");
            }
            usleep(100000);
            $status = proc_get_status($process);
        }

        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $closeCode = proc_close($process);
        $exitCode = $status['exitcode'] >= 0 ? $status['exitcode'] : $closeCode;
        if ($exitCode !== 0) {
            throw new UnprocessableContentException($failureMessage);
        }
    }

    /**
     * Find the first executable in PATH.
     *
     * @param array<string> $names Executable names.
     * @return string|null
     */
    private function findExecutable(array $names): ?string
    {
        $pathDirectories = explode(PATH_SEPARATOR, (string)getenv('PATH'));
        foreach ($names as $name) {
            foreach ($pathDirectories as $directory) {
                $path = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $name;
                if (is_file($path) && is_executable($path)) {
                    return $path;
                }
            }
        }

        return null;
    }

    /**
     * Create a private temporary directory.
     *
     * @return string
     */
    private function createTemporaryDirectory(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'attachment-preview-');
        if ($path === false || !unlink($path) || !mkdir($path, 0700)) {
            throw new RuntimeException('A temporary preview directory could not be created.');
        }

        return $path;
    }

    /**
     * Remove a temporary directory and its contents.
     *
     * @param string $directory Directory path.
     * @return void
     */
    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (new FilesystemIterator($directory) as $file) {
            if ($file->isDir() && !$file->isLink()) {
                $this->removeDirectory($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($directory);
    }

    /**
     * Stream an attachment inline without forcing download.
     *
     * @param string $id Attachment ID.
     * @param string|null $name Download name override.
     * @return \Cake\Http\Response|null
     */
    public function file($id, $name = null)
    {
        $this->request->allowMethod(['get', 'head']);
        $attachment = $this->Attachments->get($id);
        if (!file_exists($attachment->path)) {
            throw new \Exception("File {$attachment->path} cannot be read.");
        }
        $lastModified = filemtime($attachment->path);
        if ($lastModified === false) {
            throw new \Exception("File {$attachment->path} cannot be read.");
        }

        $response = $this->response->withFile(
            $attachment->path,
            ['download' => false, 'name' => $attachment->filename]
        )
            ->withType($attachment->filetype)
            ->withCache('-1 minute', '+6 month')
            ->withExpires('+6 month')
            ->withMustRevalidate(false)
            ->withModified($lastModified)
            ->withSharable(true);

        if ($response->isNotModified($this->request)) {
            return $response->withNotModified();
        }

        return $response;
    }

    /**
     * Download an attachment.
     *
     * @param string $id Attachment ID.
     * @param string|null $name Download name override.
     * @return \Cake\Http\Response|null
     */
    public function download($id, $name = null)
    {
        $this->request->allowMethod(['get', 'head']);
        $attachment = $this->Attachments->get($id);
        if (!file_exists($attachment->path)) {
            throw new \Exception("File {$attachment->path} cannot be read.");
        }
        $lastModified = filemtime($attachment->path);
        if ($lastModified === false) {
            throw new \Exception("File {$attachment->path} cannot be read.");
        }

        $response = $this->response->withFile(
            $attachment->path,
            ['download' => true, 'name' => $attachment->filename]
        )
            ->withType($attachment->filetype)
            ->withCache('-1 minute', '+6 month')
            ->withExpires('+6 month')
            ->withMustRevalidate(false)
            ->withModified($lastModified);

        if ($response->isNotModified($this->request)) {
            return $response->withNotModified();
        }

        return $response;
    }

    /**
     * Update the sequence position of an attachment.
     *
     * @param string|null $id Attachment ID.
     * @param int|string|null $newPosition New position.
     * @return void
     */
    public function updatePosition($id = null, $newPosition = null)
    {
        $this->request->allowMethod(['post']);
        $attachment = $this->Attachments->get($id);
        $attachment->sequence = $newPosition;
        if (!$this->Attachments->save($attachment)) {
            throw new UnprocessableContentException('The attachment position could not be saved.');
        }
        $this->set('success', true);
        $this->viewBuilder()->setClassName('Json')->setOption('serialize', ['success']);
    }

    /**
     * Reorder attachments for a given foreign key.
     *
     * @param string $fk Foreign key.
     * @return void
     */
    public function reorder($model, $fk)
    {
        $this->request->allowMethod(['post']);
        $model = str_replace('-', '/', $model);
        $this->Attachments->getOwnerTable($model);
        $reorder = $this->Attachments->find()->where(['model' => $model, 'foreign_key' => $fk])
            ->orderBy(['filename' => 'ASC'])->all()->toList();
        if (!$this->Attachments->setOrder($reorder)) {
            throw new UnprocessableContentException('The attachment order could not be saved.');
        }
        $this->set('success', true);
        $this->viewBuilder()->setClassName('Json')->setOption('serialize', ['success']);
    }

    /**
     * Render the attachment list for an owner model.
     *
     * @param string $model Model alias.
     * @param string $fk Foreign key.
     * @return void
     */
    public function list($model, $fk)
    {
        $this->request->allowMethod(['get']);
        $this->viewBuilder()->setTheme('Uskur/RemarkTemplate');
        $this->viewBuilder()->setLayout('Uskur/RemarkTemplate.topbar-pageaside-left');
        $model = str_replace('-', '/', $model);
        $this->Attachments->getOwnerTable($model);
        $attachments = $this->Attachments->find('all');
        $attachments->where(['Attachments.model' => $model, 'Attachments.foreign_key' => $fk]);
        if ($this->request->getQuery('filter') == 'image') {
            $attachments->where(['Attachments.filetype LIKE' => 'image%']);
        }

        $this->set('attachments', $attachments);
        $this->set('model', $model);
        $this->set('fk', $fk);
        $this->viewBuilder()->setOption('serialize', ['attachments']);
    }

    /**
     * Edit custom detail attributes for an attachment.
     *
     * @param string $id Attachment ID.
     * @return \Cake\Http\Response|null
     */
    public function fileAttribute($id)
    {
        $this->request->allowMethod(['get', 'post', 'patch', 'put']);
        $attachment = $this->Attachments->get($id);
        if ($this->request->is(['post', 'patch', 'put'])) {
            foreach (array_intersect_key($this->request->getData(), array_flip(self::DETAIL_FIELDS)) as $detail => $value) {
                $attachment->setDetail($detail, $value);
            }
            if (!$this->Attachments->save($attachment)) {
                throw new UnprocessableContentException('The attachment details could not be saved.');
            }
        }

        $this->set('attachment', $attachment);
        $this->viewBuilder()->setOption('serialize', ['attachment']);
    }

    /**
     * Stream a video attachment with byte-range support.
     *
     * @param string $id Attachment ID.
     * @param string|null $name Stream name override.
     * @return void
     * @throws \Exception
     * https://cakephp.blog/stream-video-with-cakephp-pt-1/
     */
    public function stream($id, $name = null)
    {
        $this->request->allowMethod(['get', 'head']);
        $this->buffer = 102400;
        $attachment = $this->Attachments->get($id);
        if (!str_starts_with((string)$attachment->filetype, 'video/') && !str_starts_with((string)$attachment->filetype, 'audio/')) {
            throw new UnprocessableContentException('The attachment is not a media stream.');
        }
        header('X-Content-Type-Options: nosniff');
        if (!file_exists($attachment->path)) {
            throw new \Exception("File {$attachment->path} cannot be read.");
        }
        $this->stream = fopen($attachment->path, 'rb');
        if (!$this->stream) {
            throw new \Exception('Stream could not be opened.');
        }

        ob_get_clean();
        header('Content-Type: video/mp4');
        header('Cache-Control: max-age=311040000, public');
        header('Expires: ' . gmdate('D, d M Y H:i:s', time() + 311040000) . ' GMT');
        $lastModified = filemtime($attachment->path);
        if ($lastModified === false) {
            throw new \Exception("File {$attachment->path} cannot be read.");
        }
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $lastModified) . ' GMT');
        $this->start = 0;
        $this->size = filesize($attachment->path);
        $this->end = $this->size - 1;

        header('Accept-Ranges: 0-' . $this->end);
        //set header
        if (isset($_SERVER['HTTP_RANGE'])) {
            $c_start = $this->start;
            $c_end = $this->end;

            [, $range] = explode('=', $_SERVER['HTTP_RANGE'], 2);
            if (strpos($range, ',') !== false) {
                header('HTTP/1.1 416 Requested Range Not Satisfiable');
                header("Content-Range: bytes $this->start-$this->end/$this->size");
                exit;
            }
            if ($range == '-') {
                $c_start = $this->size - substr($range, 1);
            } else {
                $range = explode('-', $range);
                $c_start = $range[0];
                $c_end = isset($range[1]) && is_numeric($range[1]) ? $range[1] : $c_end;
            }
            $c_end = $c_end > $this->end ? $this->end : $c_end;
            if ($c_start > $c_end || $c_start > $this->size - 1 || $c_end >= $this->size) {
                header('HTTP/1.1 416 Requested Range Not Satisfiable');
                header("Content-Range: bytes $this->start-$this->end/$this->size");
                exit;
            }
            $this->start = $c_start;
            $this->end = $c_end;
            $length = $this->end - $this->start + 1;
            fseek($this->stream, $this->start);
            header('HTTP/1.1 206 Partial Content');
            header('Content-Length: ' . $length);
            header("Content-Range: bytes $this->start-$this->end/" . $this->size);
        } else {
            header('Content-Length: ' . $this->size);
        }
        //stream
        $i = $this->start;
        set_time_limit(0);
        while (!feof($this->stream) && $i <= $this->end) {
            $bytesToRead = $this->buffer;
            if ($i + $bytesToRead > $this->end) {
                $bytesToRead = $this->end - $i + 1;
            }
            $data = stream_get_contents($this->stream, $bytesToRead, intval($i));
            if ($data === false) {
                throw new \Exception('Stream could not be read.');
            }
            echo $data;
            flush();
            $i += $bytesToRead;
        }

        //close
        fclose($this->stream);
        exit;
    }

    /**
     * Edit an image attachment in-place using a base64 payload.
     *
     * @param string $id Attachment ID.
     * @return \Cake\Http\Response|void
     */
    public function editImage($id)
    {
        $this->request->allowMethod(['get', 'post', 'patch', 'put']);
        $image = $this->Attachments->get($id);
        if ($this->request->is(['patch', 'post', 'put'])) {
            $data = $this->request->getData('image');
            $encoded = is_string($data) && str_starts_with($data, 'data:image/png;base64,') ? substr($data, 22) : null;
            $bytes = $encoded !== null ? base64_decode(str_replace(' ', '+', $encoded), true) : false;
            if ($bytes === false || !str_starts_with($bytes, "\x89PNG\r\n\x1a\n")
                || (@getimagesizefromstring($bytes)['mime'] ?? null) !== 'image/png') {
                throw new UnprocessableContentException('Invalid image data.');
            }
            $tempPath = tempnam(TMP, 'attachment-replace-');
            if ($tempPath === false) {
                throw new RuntimeException('The replacement image could not be staged.');
            }
            try {
                if (file_put_contents($tempPath, $bytes) === false) {
                    throw new RuntimeException('The replacement image could not be staged.');
                }
                if ($this->Attachments->replaceFile($id, $tempPath)) {
                    $this->Flash->success(__('Image modified.'));
                    $redirectTo = $this->getRequest()->getSession()->consume('Attachment.redirectAfter');
                    if ($redirectTo) {
                        return $this->redirect($redirectTo);
                    }
                } else {
                    $this->Flash->error(__('Image could not be saved. Please, try again.'));
                }
            } finally {
                if (is_file($tempPath)) {
                    unlink($tempPath);
                }
            }
        } else {
            $this->getRequest()->getSession()->write('Attachment.redirectAfter', $this->referer('/', true));
        }
        $this->set('image', $image);
    }
}
