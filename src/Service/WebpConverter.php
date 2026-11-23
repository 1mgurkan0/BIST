<?php

namespace App\Service;

final class WebpConverter
{
    private const CONVERTIBLE_MIMES = [
        'image/jpeg' => true,
        'image/png'  => true,
        'image/gif'  => true,
        'image/bmp'  => true,
        'image/x-ms-bmp' => true,
    ];

    public function __construct(
        private readonly int $photoQuality = 82,
        private readonly int $graphicQuality = 90,
        private readonly int $maxDimension = 2560,
        private readonly int $losslessColorLimit = 256,
    ) {
    }

    public function supports(string $path): bool
    {
        $mime = $this->detectMime($path);

        return $mime !== null && isset(self::CONVERTIBLE_MIMES[$mime]);
    }

    /**
     * @return string Oluşan dosyanın yolu (WebP, ya da dönüşüm uygun değilse orijinal)
     */
    public function convert(string $sourcePath, ?string $targetPath = null): string
    {
        if (!is_file($sourcePath) || !$this->supports($sourcePath)) {
            return $sourcePath;
        }

        if ($this->isAnimatedGif($sourcePath)) {
            return $sourcePath;
        }

        $targetPath ??= preg_replace('/\.[^.\/\\\\]+$/', '', $sourcePath) . '.webp';
        $tmpPath = $targetPath . '.tmp';

        try {
            if (extension_loaded('imagick') && $this->hasImagickWebp()) {
                $this->convertWithImagick($sourcePath, $tmpPath);
            } elseif (function_exists('imagewebp')) {
                $this->convertWithGd($sourcePath, $tmpPath);
            } else {
                throw new \RuntimeException('Sunucuda WebP desteği yok (Imagick veya GD+WebP gerekli).');
            }
        } catch (\Throwable $e) {
            @unlink($tmpPath);
            throw new \RuntimeException('WebP dönüşümü başarısız: ' . $e->getMessage(), 0, $e);
        }


        if (!is_file($tmpPath) || filesize($tmpPath) === 0 || filesize($tmpPath) >= filesize($sourcePath)) {
            @unlink($tmpPath);

            return $sourcePath;
        }

        if (is_file($targetPath)) {
            @unlink($targetPath);
        }
        rename($tmpPath, $targetPath);

        if ($targetPath !== $sourcePath && is_file($sourcePath)) {
            @unlink($sourcePath);
        }

        return $targetPath;
    }

    private function convertWithImagick(string $source, string $target): void
    {
        $img = new \Imagick();
        $img->readImage($source . '[0]'); // GIF ise ilk kare

        $this->autoOrientImagick($img);

        if ($this->maxDimension > 0 && max($img->getImageWidth(), $img->getImageHeight()) > $this->maxDimension) {
            $img->resizeImage(
                $this->maxDimension, $this->maxDimension,
                \Imagick::FILTER_LANCZOS, 1, true
            );
        }

        $hasAlpha = $img->getImageAlphaChannel() !== 0 && $this->imagickHasRealAlpha($img);
        $lowColor = $this->imagickColorCount($img) <= $this->losslessColorLimit;

        $img->setImageFormat('webp');
        $img->stripImage();

        if ($lowColor) {

            $img->setOption('webp:lossless', 'true');
            $img->setImageCompressionQuality(100);
        } else {
            $img->setOption('webp:lossless', 'false');
            $img->setImageCompressionQuality($hasAlpha ? $this->graphicQuality : $this->photoQuality);
            $img->setOption('webp:alpha-quality', '90');
            $img->setOption('webp:alpha-compression', '1');
            $img->setOption('webp:auto-filter', 'true');
            $img->setOption('webp:sns-strength', '70');
            $img->setOption('webp:filter-strength', '30');
        }

        $img->setOption('webp:method', '6');
        $img->setOption('webp:thread-level', '1');

        $img->writeImage('webp:' . $target);
        $img->clear();
    }

    private function convertWithGd(string $source, string $target): void
    {
        $mime = $this->detectMime($source);

        $image = match ($mime) {
            'image/jpeg' => imagecreatefromjpeg($source),
            'image/png'  => imagecreatefrompng($source),
            'image/gif'  => imagecreatefromgif($source),
            'image/bmp', 'image/x-ms-bmp' => imagecreatefrombmp($source),
            default => false,
        };

        if (!$image) {
            throw new \RuntimeException('Görsel okunamadı.');
        }

        if ($mime === 'image/jpeg') {
            $image = $this->autoOrientGd($image, $source);
        }

        if (!imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }
        imagealphablending($image, false);
        imagesavealpha($image, true);

        $w = imagesx($image);
        $h = imagesy($image);

        if ($this->maxDimension > 0 && max($w, $h) > $this->maxDimension) {
            $scale = $this->maxDimension / max($w, $h);
            $resized = imagescale($image, (int) round($w * $scale), (int) round($h * $scale), IMG_BICUBIC);
            if ($resized) {
                imagealphablending($resized, false);
                imagesavealpha($resized, true);
                $image = $resized;
            }
        }

        $hasAlpha = $mime === 'image/png' || $mime === 'image/gif';
        $quality = $hasAlpha ? $this->graphicQuality : $this->photoQuality;

        if (!imagewebp($image, $target, $quality)) {
            throw new \RuntimeException('imagewebp yazamadı.');
        }
    }


    private function detectMime(string $path): ?string
    {
        $info = @getimagesize($path);

        return $info['mime'] ?? null;
    }

    private function hasImagickWebp(): bool
    {
        return \in_array('WEBP', \Imagick::queryFormats('WEBP'), true);
    }

    private function isAnimatedGif(string $path): bool
    {
        if ($this->detectMime($path) !== 'image/gif') {
            return false;
        }

        $fh = @fopen($path, 'rb');
        if (!$fh) {
            return false;
        }

        $count = 0;
        while (!feof($fh) && $count < 2) {
            $chunk = fread($fh, 1024 * 100);
            $count += preg_match_all('#\x00\x21\xF9\x04.{4}\x00[\x2C\x21]#s', $chunk);
        }
        fclose($fh);

        return $count > 1;
    }

    private function autoOrientImagick(\Imagick $img): void
    {
        switch ($img->getImageOrientation()) {
            case \Imagick::ORIENTATION_BOTTOMRIGHT:
                $img->rotateImage('#000', 180);
                break;
            case \Imagick::ORIENTATION_RIGHTTOP:
                $img->rotateImage('#000', 90);
                break;
            case \Imagick::ORIENTATION_LEFTBOTTOM:
                $img->rotateImage('#000', -90);
                break;
        }
        $img->setImageOrientation(\Imagick::ORIENTATION_TOPLEFT);
    }

    private function autoOrientGd(\GdImage $image, string $path): \GdImage
    {
        if (!function_exists('exif_read_data')) {
            return $image;
        }

        $exif = @exif_read_data($path);
        $rotated = match ($exif['Orientation'] ?? 1) {
            3 => imagerotate($image, 180, 0),
            6 => imagerotate($image, -90, 0),
            8 => imagerotate($image, 90, 0),
            default => $image,
        };

        return $rotated ?: $image;
    }

    private function imagickHasRealAlpha(\Imagick $img): bool
    {

        try {
            $range = $img->getImageChannelRange(\Imagick::CHANNEL_ALPHA);

            return $range['minima'] < $range['maxima'];
        } catch (\Throwable) {
            return true;
        }
    }

    private function imagickColorCount(\Imagick $img): int
    {

        $probe = clone $img;
        $probe->sampleImage(256, 256);
        $count = $probe->getImageColors();
        $probe->clear();

        return $count;
    }
}
