<?php

namespace App\CustomMailDriver\Mime\Header;

use Symfony\Component\Mime\Header\AbstractHeader;

/**
 * Content-ID values that are not an addr-spec, such as a UUID with no @.
 * symfony/mime 7.4.27 rejects those in IdentificationHeader. Inline cid:
 * references still use the original value, so the header has to keep it.
 */
class RawContentIdHeader extends AbstractHeader
{
    public function __construct(private string $id)
    {
        parent::__construct('Content-ID');
    }

    public function setBody(mixed $body): void
    {
        $this->id = is_array($body) ? (string) ($body[0] ?? '') : (string) $body;
    }

    public function getBody(): array
    {
        return [$this->id];
    }

    public function getBodyAsString(): string
    {
        return '<'.$this->id.'>';
    }
}
