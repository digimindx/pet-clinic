<?php
declare(strict_types=1);

namespace Clinic\Core;

/** Marks a string as already-safe HTML (a rendered template or a form field we built). e() leaves it alone. */
final class Html
{
    public function __construct(public readonly string $html)
    {
    }

    public function __toString(): string
    {
        return $this->html;
    }
}
