<?php

/** The texts of WHMCS are not public, so {$LANG.some.key} prints its key. */
final class Words implements ArrayAccess
{
    public function __construct(private string $key = '')
    {
    }

    public function offsetGet(mixed $name): self
    {
        return new self(ltrim("$this->key.$name", '.'));
    }

    public function offsetExists(mixed $name): bool
    {
        return true;
    }

    public function offsetSet(mixed $name, mixed $value): void
    {
    }

    public function offsetUnset(mixed $name): void
    {
    }

    public function __toString(): string
    {
        return "[$this->key]";
    }
}
