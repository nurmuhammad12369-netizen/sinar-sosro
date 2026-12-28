<?php
declare(strict_types=1);

/** Kesalahan bisnis stok. httpStatus dipakai langsung oleh API (422 validasi/stok kurang, 404, 409 konflik). */
final class StockException extends RuntimeException
{
    public int $httpStatus;
    /** @var string[] */
    public array $errors;
    /** @var array|null notifikasi yang ditulis SETELAH rollback (mis. stok tidak cukup) */
    public ?array $notification;

    public function __construct(string $message, int $httpStatus = 422, array $errors = [], ?array $notification = null)
    {
        parent::__construct($message);
        $this->httpStatus   = $httpStatus;
        $this->errors       = $errors;
        $this->notification = $notification;
    }
}
