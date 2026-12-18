<?php

namespace CreditKey\Exceptions;

class ConflictResponseException extends OperationErrorException
{
    private $response;

    public function __construct(string $message, $response)
    {
        parent::__construct($message, 409);
        $this->response = $response;
    }

    public function getResponse()
    {
        return $this->response;
    }
}
