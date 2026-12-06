<?php
declare(strict_types=1);

namespace Procura\Catalog;

use InvalidArgumentException;
use Procura\Core\CodedInvalidArgumentException;
use Procura\Audit\AuditLogger;
use Procura\Auth\Authorization;
use Procura\Core\Config;
use Procura\Core\Database;
use RuntimeException;
use Procura\Core\CodedRuntimeException;

final class ProductMediaService
{
    private const MAX_BYTES = 5242880;
    private const ALLOWED_MIME = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    public function update(
        string $membershipId,
        string $organizationId,
        string $productId,
        ?array $upload,
        bool $removeImage,
        ?string $externalUrl
    ): void {
        if (!Authorization::allows($membershipId, $organizationId, 'catalog.manage')) {
            throw new CodedRuntimeException('common.error.forbidden', 'Nemate dozvolu za izmenu kataloga.');
        }

        $externalUrl = $this->validateInput($upload, $externalUrl);

        $newPath = null;
        if ($upload !== null && (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $newPath = $this->storeUpload($upload);
        }

        $db = Database::connection();
        $oldPath = null;
        try {
            $db->beginTransaction();
            $find = $db->prepare(
                'SELECT image_path, external_url FROM products
                 WHERE id = :id AND organization_id = :organization_id FOR UPDATE'
            );
            $find->execute(['id' => $productId, 'organization_id' => $organizationId]);
            $before = $find->fetch();
            if (!$before) {
                throw new CodedInvalidArgumentException('catalog.error.product_not_found', 'Proizvod nije pronađen u ovoj organizaciji.');
            }
            $oldPath = $before['image_path'] ?: null;
            $imagePath = $newPath ?? ($removeImage ? null : $oldPath);

            $update = $db->prepare(
                'UPDATE products SET image_path = :image_path, external_url = :external_url,
                 updated_at = UTC_TIMESTAMP()
                 WHERE id = :id AND organization_id = :organization_id'
            );
            $update->execute([
                'image_path' => $imagePath,
                'external_url' => $externalUrl,
                'id' => $productId,
                'organization_id' => $organizationId,
            ]);
            AuditLogger::record(
                $organizationId,
                $membershipId,
                'catalog.product.media_updated',
                'product',
                $productId,
                ['image_path' => $oldPath, 'external_url' => $before['external_url']],
                ['image_path' => $imagePath, 'external_url' => $externalUrl]
            );
            $db->commit();

            if ($oldPath !== null && $oldPath !== $imagePath) {
                $this->deleteStored($oldPath);
            }
        } catch (\Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if ($newPath !== null) {
                $this->deleteStored($newPath);
            }
            throw $exception;
        }
    }

    public function authorizedImagePath(
        string $membershipId,
        string $organizationId,
        string $productId
    ): ?string {
        if (!Authorization::allows($membershipId, $organizationId, 'catalog.view')) {
            throw new CodedRuntimeException('common.error.forbidden', 'Nemate dozvolu za pregled kataloga.');
        }
        $query = Database::connection()->prepare(
            'SELECT image_path FROM products
             WHERE id = :id AND organization_id = :organization_id AND is_active = 1'
        );
        $query->execute(['id' => $productId, 'organization_id' => $organizationId]);
        $stored = $query->fetchColumn();
        if (!is_string($stored) || $stored === '') {
            return null;
        }
        $path = $this->storageDirectory() . DIRECTORY_SEPARATOR . basename($stored);
        return is_file($path) && is_readable($path) ? $path : null;
    }

    public function validateInput(?array $upload, ?string $externalUrl): ?string
    {
        $externalUrl = trim((string) ($externalUrl ?? ''));
        if ($externalUrl !== '') {
            if (strlen($externalUrl) > 2048
                || filter_var($externalUrl, FILTER_VALIDATE_URL) === false
                || !in_array(strtolower((string) parse_url($externalUrl, PHP_URL_SCHEME)), ['http', 'https'], true)
                || parse_url($externalUrl, PHP_URL_HOST) === null
            ) {
                throw new CodedInvalidArgumentException('catalog.error.url_invalid', 'Unesite ispravnu HTTP ili HTTPS adresu.');
            }
        } else {
            $externalUrl = null;
        }

        if ($upload !== null && (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $this->validateUpload($upload);
        }

        return $externalUrl;
    }

    private function validateUpload(array $upload): string
    {
        if ((int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new CodedInvalidArgumentException('catalog.error.image_upload', 'Fotografija nije pravilno poslata.');
        }
        $tmp = $upload['tmp_name'] ?? '';
        $size = is_string($tmp) && is_file($tmp) ? filesize($tmp) : false;
        if (!is_string($tmp) || !is_uploaded_file($tmp) || $size === false || $size < 1 || $size > self::MAX_BYTES) {
            throw new CodedInvalidArgumentException('catalog.error.image_too_large', 'Fotografija mora biti manja od 5 MB.');
        }
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($tmp);
        if (!is_string($mime) || !isset(self::ALLOWED_MIME[$mime])) {
            throw new CodedInvalidArgumentException('catalog.error.image_format', 'Dozvoljeni formati su JPEG, PNG i WebP.');
        }
        $image = @getimagesize($tmp);
        if ($image === false || ($image['mime'] ?? '') !== $mime
            || (int) $image[0] < 1 || (int) $image[1] < 1
            || (int) $image[0] > 6000 || (int) $image[1] > 6000
        ) {
            throw new CodedInvalidArgumentException('catalog.error.image_invalid', 'Fajl nije ispravna slika ili su dimenzije prevelike.');
        }

        return self::ALLOWED_MIME[$mime];
    }

    private function storeUpload(array $upload): string
    {
        $extension = $this->validateUpload($upload);
        $directory = $this->storageDirectory();
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new CodedRuntimeException('common.error.generic', 'Direktorijum za fotografije nije dostupan.');
        }
        $name = bin2hex(random_bytes(24)) . '.' . $extension;
        $destination = $directory . DIRECTORY_SEPARATOR . $name;
        if (!move_uploaded_file($upload['tmp_name'], $destination)) {
            throw new CodedRuntimeException('common.error.generic', 'Fotografija nije mogla biti sačuvana.');
        }
        @chmod($destination, 0640);
        return $name;
    }

    private function storageDirectory(): string
    {
        $configured = Config::get('PRODUCT_IMAGE_STORAGE_PATH');
        $directory = $configured !== null && trim($configured) !== ''
            ? trim($configured)
            : PROCURA_ROOT . '/storage/product-images';

        // A relative path is ambiguous across web-server working directories.
        if ($directory === '' || $directory[0] !== DIRECTORY_SEPARATOR) {
            throw new CodedRuntimeException('common.error.generic', 'Putanja za fotografije mora biti apsolutna.');
        }

        $directory = rtrim($directory, DIRECTORY_SEPARATOR);
        if ($directory === '') {
            $directory = DIRECTORY_SEPARATOR;
        }

        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new CodedRuntimeException('common.error.generic', 'Direktorijum za fotografije nije dostupan.');
        }

        $realDirectory = realpath($directory);
        $publicRoot = realpath(PROCURA_ROOT . '/public');
        if ($realDirectory === false || $publicRoot === false) {
            throw new CodedRuntimeException('common.error.generic', 'Putanja za privatne fotografije nije mogla biti proverena.');
        }

        $publicPrefix = rtrim($publicRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if ($realDirectory === $publicRoot || str_starts_with($realDirectory . DIRECTORY_SEPARATOR, $publicPrefix)) {
            throw new CodedRuntimeException('common.error.generic', 'Fotografije moraju biti sačuvane izvan javnog direktorijuma.');
        }

        return $realDirectory;
    }

    private function deleteStored(string $stored): void
    {
        $path = $this->storageDirectory() . DIRECTORY_SEPARATOR . basename($stored);
        if (is_file($path)) {
            @unlink($path);
        }
    }
}
