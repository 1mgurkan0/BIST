<?php

namespace App\Service;

use App\Entity\Media;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\String\Slugger\SluggerInterface;

class MediaUploader
{
    private const ALLOWED_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    public function __construct(
        private readonly string $uploadDir,
        private readonly SluggerInterface $slugger,
        private readonly WebpConverter $webpConverter,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function upload(UploadedFile $file): Media
    {
        if (!$file->isValid()) {
            throw new \InvalidArgumentException('Yükleme hatası: ' . $file->getErrorMessage());
        }

        $mimeType = $file->getMimeType();
        $originalClientName = $file->getClientOriginalName();
        $extension = $file->guessExtension() ?: 'bin';

        if (!in_array($mimeType, self::ALLOWED_MIME_TYPES, true)) {
            throw new \InvalidArgumentException('Desteklenmeyen dosya türü. Sadece JPG, PNG, WEBP, GIF yükleyebilirsin.');
        }

        $originalName = pathinfo($originalClientName, PATHINFO_FILENAME);
        $safeName = $this->slugger->slug($originalName)->lower();
        $fileName = $safeName . '-' . uniqid() . '.' . $extension;

        $file->move($this->uploadDir, $fileName);

        $fullPath = $this->uploadDir . '/' . $fileName;

        try {
            $fullPath = $this->webpConverter->convert($fullPath);
        } catch (\Throwable $e) {
            $this->logger->warning('WebP dönüşümü atlandı: ' . $e->getMessage(), [
                'file' => $fileName,
            ]);
        }

        $finalFileName = basename($fullPath);
        $dimensions = @getimagesize($fullPath);

        $media = new Media();
        $media->setPath('uploads/media/' . $finalFileName);
        $media->setOriginalName($originalClientName);
        $media->setMimeType($dimensions['mime'] ?? $mimeType);
        $media->setSize((int) filesize($fullPath));

        if ($dimensions !== false) {
            $media->setWidth($dimensions[0]);
            $media->setHeight($dimensions[1]);
        }

        return $media;
    }
}