<?php
declare(strict_types=1);

namespace Clinic\Core;

/**
 * One row of the route table. A route says WHO may call it; the pipeline enforces it.
 * A route with no access declaration is denied (default deny).
 */
final class Route
{
    public const AUTHENTICATED = '@authenticated';

    /** null = undeclared (denied), 'public', or 'auth' */
    public ?string $access = null;
    /** @var list<string> permission codes, any one is enough */
    public array $perms = [];
    /** @var array<string,list<string|array>> */
    public array $rules = [];
    public ?string $invalidRedirect = null;
    /** @var array{0:string,1:int,2:int}|null bucket, limit, window seconds */
    public ?array $rate = null;
    public string $name = '';
    /** @var array<string,string> filled at match time */
    public array $params = [];

    /** @param array{0:class-string,1:string} $handler */
    public function __construct(public string $method, public string $pattern, public array $handler, public string $regex)
    {
    }

    public function public(): self
    {
        $this->access = 'public';
        return $this;
    }

    /** Any logged-in user, no specific permission. */
    public function authenticated(): self
    {
        $this->access = 'auth';
        return $this;
    }

    /** Logged in AND holds at least one of these permission codes. */
    public function perm(string ...$codes): self
    {
        $this->access = 'auth';
        $this->perms = $codes;
        return $this;
    }

    /** @param array<string,list<string|array>> $rules */
    public function validate(array $rules, ?string $onInvalidRedirect = null): self
    {
        $this->rules = $rules;
        $this->invalidRedirect = $onInvalidRedirect;
        return $this;
    }

    public function rate(string $bucket, int $limit, int $windowSeconds): self
    {
        $this->rate = [$bucket, $limit, $windowSeconds];
        return $this;
    }

    public function name(string $n): self
    {
        $this->name = $n;
        return $this;
    }
}
