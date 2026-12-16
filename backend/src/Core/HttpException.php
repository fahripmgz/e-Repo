<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Exception yang langsung diterjemahkan menjadi respons JSON dengan status HTTP tertentu.
 */
final class HttpException extends RuntimeException
{
    /**
     * @param array<string, string> $errors Pesan validasi per field.
     */
    public function __construct(
        public readonly int $status,
        string $message,
        public readonly array $errors = []
    ) {
        parent::__construct($message, $status);
    }

    public static function validation(array $errors, string $message = 'Data yang dikirim tidak valid.'): self
    {
        return new self(422, $message, $errors);
    }

    public static function notFound(string $message = 'Data tidak ditemukan.'): self
    {
        return new self(404, $message);
    }

    public static function forbidden(string $message = 'Anda tidak memiliki akses untuk tindakan ini.'): self
    {
        return new self(403, $message);
    }
}
