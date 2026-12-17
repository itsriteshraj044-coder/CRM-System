<?php
declare(strict_types=1);

namespace App\Services\Meta;

final class MetaApiException extends \RuntimeException
{
    public function __construct(string $message, int $code = 0, public readonly ?int $subcode = null, public readonly bool $transient = false)
    {
        parent::__construct($message, $code);
    }

    /** OAuth / token problems that require the organization to reconnect Facebook. */
    public function needsReauth(): bool
    {
        return $this->code === 190 || in_array($this->subcode, [458, 459, 460, 463, 464, 467, 492], true) || $this->code === 102;
    }

    /** Errors that will not go away by retrying (token, permission, object no longer exists). */
    public function isPermanent(): bool
    {
        return !$this->transient && ($this->needsReauth() || $this->isPermission() || $this->code === 100);
    }

    /** Missing permission / app review issues. */
    public function isPermission(): bool
    {
        return in_array($this->code, [10, 200, 210, 230, 294], true) || ($this->code >= 200 && $this->code <= 299);
    }
}
