<?php
declare(strict_types=1);

/** Kesalahan API dengan kode status HTTP. */
final class ApiException extends RuntimeException
{
    public int $status;
    /** @var string[] */
    public array $messages;
    /** @var array<string,string|int> */
    public array $headers;

    public function __construct(string $message, int $status = 400, array $messages = [], array $headers = [])
    {
        parent::__construct($message);
        $this->status   = $status;
        $this->messages = $messages ?: [$message];
        $this->headers  = $headers;
    }
}
