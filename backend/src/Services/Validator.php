<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\HttpException;

/**
 * Pengumpul pesan validasi. Panggil assert() di akhir untuk melempar 422 jika ada error.
 */
final class Validator
{
    /** @var array<string, string> */
    private array $errors = [];

    public function required(string $field, mixed $value, string $label): self
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            $this->add($field, "$label wajib diisi.");
        }
        return $this;
    }

    public function length(string $field, string $value, int $min, int $max, string $label): self
    {
        $len = mb_strlen($value);
        if ($len < $min || $len > $max) {
            $this->add($field, "$label harus $min sampai $max karakter.");
        }
        return $this;
    }

    public function pattern(string $field, string $value, string $regex, string $message): self
    {
        if (!preg_match($regex, $value)) {
            $this->add($field, $message);
        }
        return $this;
    }

    public function in(string $field, mixed $value, array $allowed, string $label): self
    {
        if (!in_array($value, $allowed, true)) {
            $this->add($field, "$label tidak valid.");
        }
        return $this;
    }

    public function email(string $field, string $value): self
    {
        if ($value !== '' && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            $this->add($field, 'Format email tidak valid.');
        }
        return $this;
    }

    public function add(string $field, string $message): self
    {
        $this->errors[$field] ??= $message;
        return $this;
    }

    public function has(string $field): bool
    {
        return isset($this->errors[$field]);
    }

    public function assert(): void
    {
        if ($this->errors !== []) {
            throw HttpException::validation($this->errors);
        }
    }
}
