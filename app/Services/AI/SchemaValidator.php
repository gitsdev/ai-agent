<?php

namespace App\Services\AI;

/**
 * Minimal JSON-schema check for AI output (types, required, enum, min/max, items, nested objects).
 * Providers are asked for schema-constrained JSON, but the output is validated again before use.
 */
class SchemaValidator
{
    /** @return list<string> problems; empty when valid */
    public function validate(mixed $value, array $schema, string $path = '$'): array
    {
        $types = (array) ($schema['type'] ?? []);
        if ($types && ! $this->matchesType($value, $types)) {
            return ["{$path}: expected ".implode('|', $types).', got '.get_debug_type($value)];
        }
        if ($value === null) {
            return [];
        }

        $errors = [];
        if (isset($schema['enum']) && ! in_array($value, $schema['enum'], true)) {
            $errors[] = "{$path}: not one of ".implode(', ', array_map('json_encode', $schema['enum']));
        }
        if (is_int($value) || is_float($value)) {
            if (isset($schema['minimum']) && $value < $schema['minimum']) {
                $errors[] = "{$path}: below {$schema['minimum']}";
            }
            if (isset($schema['maximum']) && $value > $schema['maximum']) {
                $errors[] = "{$path}: above {$schema['maximum']}";
            }
        }
        if (is_array($value) && array_is_list($value) && isset($schema['items'])) {
            foreach ($value as $i => $item) {
                array_push($errors, ...$this->validate($item, $schema['items'], "{$path}[{$i}]"));
            }
        }
        if (is_array($value) && in_array('object', $types, true)) {
            foreach ((array) ($schema['required'] ?? []) as $key) {
                if (! array_key_exists($key, $value)) {
                    $errors[] = "{$path}.{$key}: missing";
                }
            }
            foreach ((array) ($schema['properties'] ?? []) as $key => $sub) {
                if (array_key_exists($key, $value)) {
                    array_push($errors, ...$this->validate($value[$key], $sub, "{$path}.{$key}"));
                }
            }
        }

        return $errors;
    }

    private function matchesType(mixed $v, array $types): bool
    {
        foreach ($types as $t) {
            $ok = match ($t) {
                'object' => is_array($v) && ($v === [] || ! array_is_list($v)),
                'array' => is_array($v) && array_is_list($v),
                'string' => is_string($v),
                'integer' => is_int($v) || (is_float($v) && floor($v) === $v),
                'number' => is_int($v) || is_float($v),
                'boolean' => is_bool($v),
                'null' => $v === null,
                default => true,
            };
            if ($ok) {
                return true;
            }
        }

        return false;
    }
}
