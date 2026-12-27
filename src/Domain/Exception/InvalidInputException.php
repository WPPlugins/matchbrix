<?php

declare(strict_types=1);

namespace SupplierMatch\Domain\Exception;

use RuntimeException;

/**
 * Domain/CSV input validation rejection prior to match persistence.
 */
final class InvalidInputException extends RuntimeException
{
    /** @var string */
    private $errorCode;

    /** @var int */
    private $rowNo;

    /** @var string */
    private $fieldName;

    public function __construct(string $errorCode, string $message, int $rowNo = 0, string $fieldName = '')
    {
        parent::__construct($message);
        $this->errorCode = $errorCode;
        $this->rowNo = $rowNo;
        $this->fieldName = $fieldName;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public function getRowNo(): int
    {
        return $this->rowNo;
    }

    public function getFieldName(): string
    {
        return $this->fieldName;
    }
}
