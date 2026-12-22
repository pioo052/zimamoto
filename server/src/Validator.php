<?php
declare(strict_types=1);

namespace Zimamoto;

/**
 * Small rule-based input validator.
 * Rule syntax: "required|string|max:120", "nullable|integer|min:1", "in:a,b,c",
 * "array|min:1", "email".
 */
final class Validator
{
    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $rules
     * @param array<string, string> $labels field => human label
     * @return array<string, mixed>
     */
    public static function validate(array $data, array $rules, array $labels = []): array
    {
        $errors = [];
        $clean = [];

        foreach ($rules as $field => $ruleString) {
            $parts = explode('|', $ruleString);
            $value = $data[$field] ?? null;
            $label = $labels[$field] ?? ucfirst(str_replace('_', ' ', $field));
            $required = in_array('required', $parts, true);
            $isArrayRule = in_array('array', $parts, true);

            $isEmpty = $value === null || (is_string($value) && trim($value) === '') || ($isArrayRule && $value === []);
            if ($isEmpty) {
                if ($required) {
                    $errors[$field][] = "{$label} is required.";
                    continue;
                }
                $clean[$field] = $isArrayRule ? [] : null;
                continue;
            }

            foreach ($parts as $rule) {
                if (!str_contains($rule, ':')) {
                    continue;
                }
                [$name, $arg] = explode(':', $rule, 2);
                if ($name === 'max') {
                    $max = (int) $arg;
                    if (is_array($value)) {
                        if (count($value) > $max) {
                            $errors[$field][] = "{$label} must not have more than {$max} items.";
                        }
                    } elseif (mb_strlen((string) $value) > $max) {
                        $errors[$field][] = "{$label} must not be longer than {$max} characters.";
                    }
                } elseif ($name === 'min') {
                    $min = (int) $arg;
                    if (is_array($value)) {
                        if (count($value) < $min) {
                            $unit = $min === 1 ? 'item' : 'items';
                            $errors[$field][] = "{$label} must have at least {$min} {$unit}.";
                        }
                    } elseif (is_numeric($value) && !in_array('string', $parts, true)) {
                        if ((float) $value < $min) {
                            $errors[$field][] = "{$label} must be at least {$min}.";
                        }
                    } elseif (mb_strlen((string) $value) < $min) {
                        $errors[$field][] = "{$label} must be at least {$min} characters.";
                    }
                } elseif ($name === 'in') {
                    $allowed = explode(',', $arg);
                    if (!is_scalar($value) || !in_array((string) $value, $allowed, true)) {
                        $errors[$field][] = "{$label} must be one of: " . implode(', ', $allowed) . '.';
                    }
                }
            }
            if (isset($errors[$field])) {
                continue;
            }

            if (in_array('integer', $parts, true)) {
                if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1)) {
                    $errors[$field][] = "{$label} must be a whole number.";
                    continue;
                }
                $clean[$field] = (int) $value;
            } elseif ($isArrayRule) {
                if (!is_array($value)) {
                    $errors[$field][] = "{$label} must be a list.";
                    continue;
                }
                $clean[$field] = array_values($value);
            } elseif (in_array('email', $parts, true)) {
                $email = filter_var(trim((string) $value), FILTER_VALIDATE_EMAIL);
                if ($email === false) {
                    $errors[$field][] = "{$label} must be a valid email address.";
                    continue;
                }
                $clean[$field] = strtolower((string) $email);
            } else {
                $clean[$field] = is_string($value) ? trim($value) : $value;
            }
        }

        if ($errors !== []) {
            throw new ApiException(422, 'Please correct the highlighted fields.', $errors);
        }
        return $clean;
    }
}
