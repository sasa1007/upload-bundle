<?php

namespace Backend2Plus\UploadBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use Symfony\Component\HttpFoundation\JsonResponse;

class UploadService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private FilesystemOperator $publicUploadsFilesystem,
        private FilesystemOperator $privateUploadsFilesystem,
        private int $privateMaxWidth = 1200,
        private int $privateMaxHeight = 1200,
        private int $publicMaxWidth = 2560,
        private int $publicMaxHeight = 1440,
        private int $quality = 85,
    ) {}

    public function moveFile($uploadedFile, bool $filePathClean): array
    {
        $fileName = $uploadedFile->getClientOriginalName();
        $fileSize = $uploadedFile->getSize();
        
        // Proveravamo da li je fajl slika i da li je private upload
        $isImage = $this->isImageFile($uploadedFile);
        
        if ($isImage) {
            // Resizeujemo sliku - različite dimenzije za private i public
            $resizedImagePath = $this->resizeImage($uploadedFile, $filePathClean);
            $stream = fopen($resizedImagePath, 'r');
            $fileSize = filesize($resizedImagePath);
        } else {
            $stream = fopen($uploadedFile->getPathname(), 'r');
        }

        if ($filePathClean) {
            $this->privateUploadsFilesystem->writeStream($fileName, $stream);
        } else {
            $this->publicUploadsFilesystem->writeStream($fileName, $stream);
        }

        if (is_resource($stream)) {
            fclose($stream);
        }
        
        // Brišemo privremeni fajl ako je kreiran
        if ($isImage && isset($resizedImagePath)) {
            unlink($resizedImagePath);
        }

        return [$fileName, $fileSize];
    }
    
    private function isImageFile($uploadedFile): bool
    {
        $allowedMimeTypes = ['image/jpeg', 'image/jpg', 'image/png', 'image/gif', 'image/webp'];
        $mimeType = $uploadedFile->getMimeType();
        
        return in_array($mimeType, $allowedMimeTypes);
    }
    
    private function resizeImage($uploadedFile, bool $isPrivate): string
    {
        $sourcePath = $uploadedFile->getPathname();
        $mimeType = $uploadedFile->getMimeType();
        
        // Kreiranje privremenog fajla
        $tempPath = sys_get_temp_dir() . '/' . uniqid('resized_') . '.jpg';
        
        // Učitavanje originalne slike
        $sourceImage = null;
        switch ($mimeType) {
            case 'image/jpeg':
            case 'image/jpg':
                $sourceImage = imagecreatefromjpeg($sourcePath);
                if ($sourceImage) {
                    $sourceImage = $this->applyExifOrientation($sourceImage, $sourcePath);
                }
                break;
            case 'image/png':
                $sourceImage = imagecreatefrompng($sourcePath);
                break;
            case 'image/gif':
                $sourceImage = imagecreatefromgif($sourcePath);
                break;
            case 'image/webp':
                $sourceImage = imagecreatefromwebp($sourcePath);
                break;
            default:
                throw new \Exception('Unsupported image format');
        }
        
        if (!$sourceImage) {
            throw new \Exception('Failed to load image');
        }
        
        // Dohvatanje dimenzija originalne slike
        $originalWidth = imagesx($sourceImage);
        $originalHeight = imagesy($sourceImage);
        
        // Biranje dimenzija na osnovu tipa upload-a
        $maxWidth = $isPrivate ? $this->privateMaxWidth : $this->publicMaxWidth;
        $maxHeight = $isPrivate ? $this->privateMaxHeight : $this->publicMaxHeight;
        
        // Izračunavanje novih dimenzija
        $ratio = min($maxWidth / $originalWidth, $maxHeight / $originalHeight);
        
        if ($ratio >= 1) {
            // Slika je manja od maksimuma, ne treba resize
            $newWidth = $originalWidth;
            $newHeight = $originalHeight;
        } else {
            $newWidth = (int)($originalWidth * $ratio);
            $newHeight = (int)($originalHeight * $ratio);
        }
        
        // Kreiranje nove slike sa novim dimenzijama
        $newImage = imagecreatetruecolor($newWidth, $newHeight);
        
        // Omogućavanje transparencije za PNG
        imagealphablending($newImage, false);
        imagesavealpha($newImage, true);
        
        // Resizeovanje slike
        imagecopyresampled($newImage, $sourceImage, 0, 0, 0, 0, $newWidth, $newHeight, $originalWidth, $originalHeight);
        
        // Sačuvavanje resizeovane slike
        imagejpeg($newImage, $tempPath, $this->quality);
        
        // Oslobađanje memorije
        imagedestroy($sourceImage);
        imagedestroy($newImage);
        
        return $tempPath;
    }

    /**
     * Telefon snima JPEG položeno i upiše EXIF Orientation; GD pri ponovnom snimanju
     * gubi EXIF, pa se pikseli okreću ovde da slika ne ispadne zarotirana.
     */
    private function applyExifOrientation(\GdImage $image, string $path): \GdImage
    {
        $orientation = $this->readExifOrientation($path);

        switch ($orientation) {
            case 2:
                imageflip($image, IMG_FLIP_HORIZONTAL);
                return $image;
            case 3:
                return $this->rotateImage($image, 180);
            case 4:
                imageflip($image, IMG_FLIP_VERTICAL);
                return $image;
            case 5:
                $image = $this->rotateImage($image, -90);
                imageflip($image, IMG_FLIP_HORIZONTAL);
                return $image;
            case 6:
                return $this->rotateImage($image, -90);
            case 7:
                $image = $this->rotateImage($image, 90);
                imageflip($image, IMG_FLIP_HORIZONTAL);
                return $image;
            case 8:
                return $this->rotateImage($image, 90);
            default:
                return $image;
        }
    }

    private function rotateImage(\GdImage $image, int $angle): \GdImage
    {
        $rotated = imagerotate($image, $angle, 0);
        if (!$rotated) {
            return $image;
        }
        imagedestroy($image);

        return $rotated;
    }

    /** EXIF tag 0x0112 iz APP1 segmenta; radi i bez ext-exif. 0 kad ga nema. */
    private function readExifOrientation(string $path): int
    {
        if (function_exists('exif_read_data')) {
            $exif = @exif_read_data($path);

            return is_array($exif) && isset($exif['Orientation']) ? (int) $exif['Orientation'] : 0;
        }

        $handle = @fopen($path, 'rb');
        if (!$handle) {
            return 0;
        }

        try {
            if (fread($handle, 2) !== "\xFF\xD8") {
                return 0;
            }

            while (!feof($handle)) {
                $marker = fread($handle, 2);
                if (strlen($marker) < 2 || $marker[0] !== "\xFF") {
                    return 0;
                }
                $code = ord($marker[1]);
                if ($code === 0xDA || $code === 0xD9) {
                    return 0;
                }

                $lengthBytes = fread($handle, 2);
                if (strlen($lengthBytes) < 2) {
                    return 0;
                }
                $length = unpack('n', $lengthBytes)[1] - 2;
                if ($length < 0) {
                    return 0;
                }

                if ($code !== 0xE1) {
                    fseek($handle, $length, SEEK_CUR);
                    continue;
                }

                $segment = (string) fread($handle, $length);
                if (strncmp($segment, "Exif\0\0", 6) === 0) {
                    return $this->orientationFromTiff(substr($segment, 6));
                }
            }
        } finally {
            fclose($handle);
        }

        return 0;
    }

    private function orientationFromTiff(string $tiff): int
    {
        if (strlen($tiff) < 8) {
            return 0;
        }

        $order = substr($tiff, 0, 2);
        if ($order !== 'II' && $order !== 'MM') {
            return 0;
        }
        $short = $order === 'II' ? 'v' : 'n';
        $long = $order === 'II' ? 'V' : 'N';

        $ifd = unpack($long, substr($tiff, 4, 4))[1];
        if ($ifd + 2 > strlen($tiff)) {
            return 0;
        }

        $count = unpack($short, substr($tiff, $ifd, 2))[1];
        for ($i = 0; $i < $count; ++$i) {
            $entry = $ifd + 2 + $i * 12;
            if ($entry + 12 > strlen($tiff)) {
                return 0;
            }
            if (unpack($short, substr($tiff, $entry, 2))[1] === 0x0112) {
                return unpack($short, substr($tiff, $entry + 8, 2))[1];
            }
        }

        return 0;
    }

    public function createMediaObjectForEntities($result, $entityConnect, $method, $repository, $mediaObjectClass): JsonResponse
    {
        foreach ($result as $item) {
            if (isset($item['mediaObjectId'], $item['entityId'])) {
                $mediaObject = $this->entityManager->find($mediaObjectClass, $item['mediaObjectId']);
                $entityObject = $repository->find($item['entityId']);
                $entityConnectCreate = new $entityConnect();
                $entityConnectCreate->setMediaObject($mediaObject);
                $entityConnectCreate->$method($entityObject);
                $this->entityManager->persist($entityConnectCreate);
            }
        }

        $this->entityManager->flush();
        return new JsonResponse(['success' => true]);
    }
}
