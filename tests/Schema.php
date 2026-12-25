<?php

/** Checks a decoded JSON value (objects as stdClass) against the parts of JSON Schema the contract uses. */
final class Schema
{
    private object $contract;

    public function __construct(string $file)
    {
        $this->contract = json_decode(file_get_contents($file), false, 512, JSON_THROW_ON_ERROR);
    }

    /** @return string[] what does not match the contract in one request and its answer */
    public function exchange(string $method, string $path, ?string $body, int $status, string $answer): array
    {
        $operation = $this->operation(strtolower($method), $path);
        if (!$operation) {
            return ["$method $path is not in the contract"];
        }
        $found = [];
        if ($body !== null && $body !== '') {
            $schema = $operation->requestBody->content->{'application/json'}->schema ?? null;
            $found = $schema ? $this->check(json_decode($body), $schema, 'request') : ['a body is sent but the contract has none'];
        }
        $response = $operation->responses->{(string) $status} ?? null;
        if (!$response) {
            return [...$found, "status $status is not in the contract"];
        }
        $response = $this->resolve($response);
        return [...$found, ...$this->check(json_decode($answer), $response->content->{'application/json'}->schema, 'answer')];
    }

    /** @return string[] */
    public function event(string $body): array
    {
        $event = json_decode($body);
        $webhook = $this->contract->webhooks->{$event->type}->post;
        return $this->check($event, $webhook->requestBody->content->{'application/json'}->schema, 'event');
    }

    private function operation(string $method, string $path): ?object
    {
        foreach (get_object_vars($this->contract->paths) as $template => $item) {
            $pattern = '~^' . preg_replace('~\{[a-z_]+\}~', '[A-Za-z0-9._-]{1,64}', $template) . '$~';
            if (preg_match($pattern, strtok($path, '?')) && isset($item->$method)) {
                return $item->$method;
            }
        }
        return null;
    }

    private function resolve(object $node): object
    {
        while (isset($node->{'$ref'})) {
            $target = $this->contract;
            foreach (explode('/', substr($node->{'$ref'}, 2)) as $step) {
                $target = $target->$step;
            }
            $node = $target;
        }
        return $node;
    }

    private function check(mixed $value, object $schema, string $at): array
    {
        $schema = $this->resolve($schema);
        $found = [];
        foreach ($schema->allOf ?? [] as $part) {
            $found = [...$found, ...$this->check($value, $part, $at)];
        }
        if (isset($schema->oneOf)) {
            $passing = array_filter($schema->oneOf, fn ($part) => $this->check($value, $part, $at) === []);
            if (count($passing) !== 1) {
                $found[] = "$at matches " . count($passing) . ' of its forms';
            }
        }
        if (isset($schema->type) && !in_array($this->typeOf($value), (array) $schema->type, true)) {
            return [...$found, "$at is " . $this->typeOf($value) . ', not ' . implode(' or ', (array) $schema->type)];
        }
        if (isset($schema->enum) && !in_array($value, $schema->enum, true)) {
            $found[] = "$at has the unknown value " . json_encode($value);
        }
        if (is_string($value)) {
            if (isset($schema->pattern) && !preg_match('~' . $schema->pattern . '~', $value)) {
                $found[] = "$at does not match {$schema->pattern}";
            }
            if (strlen($value) < ($schema->minLength ?? 0)) {
                $found[] = "$at is too short";
            }
        }
        if (is_int($value) && $value < ($schema->minimum ?? $value)) {
            $found[] = "$at is below {$schema->minimum}";
        }
        if (is_array($value) && isset($schema->items)) {
            foreach ($value as $i => $item) {
                $found = [...$found, ...$this->check($item, $schema->items, "{$at}[$i]")];
            }
        }
        return is_object($value) ? [...$found, ...$this->checkObject($value, $schema, $at)] : $found;
    }

    private function checkObject(object $value, object $schema, string $at): array
    {
        $found = [];
        foreach ($schema->required ?? [] as $name) {
            if (!property_exists($value, $name)) {
                $found[] = "$at.$name is missing";
            }
        }
        if (count(get_object_vars($value)) < ($schema->minProperties ?? 0)) {
            $found[] = "$at is empty";
        }
        foreach (get_object_vars($value) as $name => $item) {
            if (isset($schema->propertyNames)) {
                $found = [...$found, ...$this->check((string) $name, $schema->propertyNames, "the name $at.$name")];
            }
            $itemSchema = $schema->properties->$name ?? $schema->additionalProperties ?? null;
            if (is_object($itemSchema)) {
                $found = [...$found, ...$this->check($item, $itemSchema, "$at.$name")];
            }
        }
        return $found;
    }

    private function typeOf(mixed $value): string
    {
        return ['NULL' => 'null', 'boolean' => 'boolean', 'integer' => 'integer', 'double' => 'number', 'string' => 'string', 'array' => 'array', 'object' => 'object'][gettype($value)];
    }
}
