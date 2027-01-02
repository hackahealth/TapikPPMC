<?php
declare(strict_types=1);
namespace App\Mcp;

/** Captures an existing API action's response without an HTTP self-call. */
final class ApiResponse extends \Exception
{
    public function __construct(public readonly mixed $data, public readonly int $status, public readonly ?string $mime = null)
    {
        parent::__construct('API response', $status);
    }
}
