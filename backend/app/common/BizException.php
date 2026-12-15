<?php
declare(strict_types=1);

namespace app\common;

use RuntimeException;

class BizException extends RuntimeException
{
    private int $bizCode;
    private int $httpStatus;
    private mixed $data;

    public function __construct(string $message, int $bizCode = 40000, int $httpStatus = 400, mixed $data = null)
    {
        parent::__construct($message, $bizCode);
        $this->bizCode = $bizCode;
        $this->httpStatus = $httpStatus;
        $this->data = $data;
    }

    public function getBizCode(): int
    {
        return $this->bizCode;
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }

    public function getData(): mixed
    {
        return $this->data;
    }
}
