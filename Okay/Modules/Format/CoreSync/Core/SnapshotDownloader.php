<?php

namespace Okay\Modules\Format\CoreSync\Core;

use Okay\Modules\Format\CoreSync\Core\Apply\ProductDocumentStore;
use Okay\Modules\Format\CoreSync\Core\Exceptions\Sha256MismatchException;
use Psr\Log\LoggerInterface;

/**
 * Движок скачивания набора: качает каждый files[]-файл в staging, сверяет sha256,
 * поддерживает resume (verified скипается, pending/failed докачивается) и кооперативную отмену
 * (проверка между файлами). Чистое ядро — без БД: чекпоинт-состояние через FileCheckpointStore,
 * отмена через callable. Применение данных — вне ответственности (M2).
 */
class SnapshotDownloader
{
    /** @var SnapshotHttpClient */
    private $http;

    /** @var LoggerInterface|null */
    private $logger;

    /**
     * Своё хранилище документов: файл с хешем, который уже лежит в хранилище, не качается, а байты
     * документов за обмен ограничены настройкой модуля. Не доехавший файл Applier примет за pending.
     *
     * @var ProductDocumentStore|null
     */
    private $documentStore;

    public function __construct(
        SnapshotHttpClient $http,
        ?LoggerInterface $logger = null,
        ?ProductDocumentStore $documentStore = null
    ) {
        $this->http = $http;
        $this->logger = $logger;
        $this->documentStore = $documentStore;
    }

    /**
     * @param array<int, array<string, mixed>> $files    манифестные спеки (name/sha256/bytes/rows)
     * @param callable():bool                   $isCancelled кооперативная отмена (проверяется между файлами)
     * @param string|null $documentsMode режим документов манифеста; документы качаются только для
     *        store (пропуск по хешу и лимит байт). Старая форма без ключа манифеста документы не
     *        качает: CoreSync 1.9.1 их не применяет, чекпоинт сразу applied (staging им не нужен)
     * @return string Contract::STATUS_DOWNLOADED | Contract::STATUS_CANCELLED
     * @throws Sha256MismatchException набор не готов — sha256 не сошёлся после перекачек
     */
    public function download(
        string $baseUrl,
        string $channelCode,
        string $token,
        array $files,
        string $stagingDir,
        FileCheckpointStore $checkpoints,
        callable $isCancelled,
        ?string $documentsMode = null
    ): string {
        if (!is_dir($stagingDir) && !@mkdir($stagingDir, 0775, true) && !is_dir($stagingDir)) {
            throw new Sha256MismatchException('Не удалось создать staging-директорию: ' . $stagingDir);
        }

        $store = $documentsMode === Contract::PRODUCT_DOCUMENTS_MODE_STORE ? $this->documentStore : null;
        $documentBudget = $store !== null ? $store->downloadBudget() : null;
        $documentBytes = 0;
        foreach ($files as $file) {
            if ($isCancelled()) {
                $this->log('info', 'CoreSync: отмена перед файлом, набор не завершён');

                return Contract::STATUS_CANCELLED;
            }

            $name = (string) ($file['name'] ?? '');
            $expected = strtolower((string) ($file['sha256'] ?? ''));
            if ($name === '' || $expected === '') {
                throw new Sha256MismatchException('Некорректная запись files[] в манифесте (нет name/sha256)');
            }
            if ($name !== basename($name) || strpos($name, '\\') !== false || strpos($name, "\0") !== false
                || is_link($stagingDir)) {
                throw new Sha256MismatchException('Небезопасный staging path или имя файла');
            }

            $destPath = rtrim($stagingDir, '/') . '/' . $name;
            $isDocument = ($file['role'] ?? null) === 'product_document';
            if ($isDocument && $documentsMode !== Contract::PRODUCT_DOCUMENTS_MODE_STORE) {
                if ($checkpoints->getStatus($name) !== Contract::FILE_APPLIED) {
                    $checkpoints->setStatus($name, Contract::FILE_APPLIED);
                }
                continue;
            }
            if ($isDocument && $store !== null && $store->hasStoredFile($expected, (int) ($file['bytes'] ?? 0))) {
                continue;
            }
            // A DB checkpoint does not prove that a retired/replaced staging file still exists.
            if ($checkpoints->getStatus($name) === Contract::FILE_VERIFIED
                && StagedSnapshotFile::matches($destPath, $expected, $file)) {
                continue;
            }
            if ($isDocument && $documentBudget !== null) {
                $bytes = (int) ($file['bytes'] ?? 0);
                // Первый документ обмена качается всегда, иначе файл больше лимита не доехал бы никогда.
                if ($documentBytes > 0 && $documentBytes + $bytes > $documentBudget) {
                    $this->log('info', 'CoreSync: документ отложен до следующего обмена (лимит байт): ' . $name);
                    continue;
                }
                $documentBytes += $bytes;
            }

            $checkpoints->setStatus($name, Contract::FILE_PENDING);
            try {
                $this->downloadAndVerify($baseUrl, $channelCode, $token, $name, $expected, $destPath, $checkpoints, $file);
            } catch (Sha256MismatchException $e) {
                // filter_seo: файл, не сошедшийся с манифестом, роняет только свой блок (контракт
                // filter-seo/v1 раздел 3). Остальной снимок применяется, FilterSeoApplier сам
                // перепроверит байты и отчитается invalid_row на весь файл.
                if (!in_array($name, Contract::FILTER_SEO_FILES, true)) {
                    throw $e;
                }
                $this->log('warning', 'CoreSync: файл SEO фильтра не прошёл проверку, блок filter_seo не применится: ' . $name);
            }
        }

        return Contract::STATUS_DOWNLOADED;
    }

    /**
     * @throws Sha256MismatchException
     */
    private function downloadAndVerify(
        string $baseUrl,
        string $channelCode,
        string $token,
        string $name,
        string $expected,
        string $destPath,
        FileCheckpointStore $checkpoints,
        array $file
    ): void {
        $attempt = 0;
        while ($attempt < Contract::MAX_FILE_RETRIES) {
            $attempt++;
            try {
                $this->assertSafeDestination($destPath);
                $isDocument = ($file['role'] ?? null) === 'product_document';
                if ($isDocument) {
                    $this->http->downloadFile(
                        $baseUrl,
                        $channelCode,
                        $token,
                        $name,
                        $destPath,
                        Contract::PRODUCT_DOCUMENT_MAX_BYTES
                    );
                } else {
                    // Preserve the frozen v1-v3 call shape for existing clients and test doubles.
                    $this->http->downloadFile($baseUrl, $channelCode, $token, $name, $destPath);
                }
                $checkpoints->setStatus($name, Contract::FILE_DOWNLOADED);
            } catch (\Exception $e) {
                $this->log('warning', 'CoreSync: сбой скачивания ' . $name . ' (попытка ' . $attempt . '): ' . $e->getMessage());
                continue;
            }

            if (StagedSnapshotFile::matches($destPath, $expected, $file)) {
                $checkpoints->setStatus($name, Contract::FILE_VERIFIED);

                return;
            }

            $this->log('warning', 'CoreSync: sha256 не совпал для ' . $name . ' (попытка ' . $attempt . ')');
        }

        $checkpoints->setStatus($name, Contract::FILE_FAILED);
        throw new Sha256MismatchException('sha256 не совпал для файла снапшота: ' . $name);
    }

    private function assertSafeDestination(string $path): void
    {
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new Sha256MismatchException('Небезопасный staging file');
        }
        $stat = @lstat($path);
        if (is_array($stat) && $stat['nlink'] !== 1) {
            throw new Sha256MismatchException('Небезопасный staging hardlink');
        }
    }

    private function log(string $level, string $message): void
    {
        if ($this->logger === null) {
            return;
        }
        if ($level === 'warning') {
            $this->logger->warning($message);
        } else {
            $this->logger->info($message);
        }
    }
}
