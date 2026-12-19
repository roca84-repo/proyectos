<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Validación en servidor. Reglas separadas por |:
 * required, nullable, string, email, int, numeric, min:n, max:n, in:a,b, rfc, phone, postal,
 * date, confirmed, unique:tabla,columna[,ignorarId[,columnaEmpresa]], regex:/.../, array, time
 */
final class Validator
{
    private const MESSAGES = [
        'required' => 'Este campo es obligatorio.',
        'email' => 'Escribe un correo válido.',
        'int' => 'Debe ser un número entero.',
        'numeric' => 'Debe ser un número.',
        'min' => 'Debe tener al menos :p.',
        'max' => 'No puede exceder :p.',
        'in' => 'El valor seleccionado no es válido.',
        'rfc' => 'El RFC no tiene un formato válido.',
        'phone' => 'Escribe un teléfono de 10 dígitos.',
        'postal' => 'El código postal debe tener 5 dígitos.',
        'date' => 'Escribe una fecha válida.',
        'confirmed' => 'La confirmación no coincide.',
        'unique' => 'Ya existe un registro con este valor.',
        'regex' => 'El formato no es válido.',
        'array' => 'Selección inválida.',
        'time' => 'Escribe una hora válida (HH:MM).',
        'password' => 'Usa al menos 10 caracteres con letras y números.',
    ];

    public function __construct(private ?Database $db = null)
    {
    }

    /** @return array datos validados (solo las llaves con reglas) */
    public function validate(array $input, array $rules): array
    {
        $errors = [];
        $clean = [];
        foreach ($rules as $field => $ruleString) {
            $rulesList = is_array($ruleString) ? $ruleString : explode('|', $ruleString);
            $value = $input[$field] ?? null;
            if (is_string($value)) {
                $value = trim($value);
            }
            $empty = $value === null || $value === '' || $value === [];
            if ($empty) {
                if (in_array('required', $rulesList, true)) {
                    $errors[$field] = self::MESSAGES['required'];
                } else {
                    $clean[$field] = in_array('array', $rulesList, true) ? [] : null;
                }
                continue;
            }
            $numeric = (bool) array_intersect(['int', 'numeric'], $rulesList);
            foreach ($rulesList as $rule) {
                [$name, $param] = array_pad(explode(':', $rule, 2), 2, null);
                $ok = match ($name) {
                    'required', 'nullable', 'string' => true,
                    'email' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false && strlen($value) <= 190,
                    'int' => filter_var($value, FILTER_VALIDATE_INT) !== false,
                    'numeric' => is_numeric($value),
                    'min' => $numeric ? (float) $value >= (float) $param : mb_strlen((string) $value) >= (int) $param,
                    'max' => $numeric ? (float) $value <= (float) $param : mb_strlen((string) $value) <= (int) $param,
                    'in' => in_array((string) $value, explode(',', (string) $param), true),
                    'rfc' => (bool) preg_match('/^[A-ZÑ&]{3,4}\d{6}[A-Z0-9]{3}$/u', mb_strtoupper((string) $value)),
                    'phone' => (bool) preg_match('/^\d{10}$/', preg_replace('/\D/', '', (string) $value)),
                    'postal' => (bool) preg_match('/^\d{5}$/', (string) $value),
                    'date' => ($d = \DateTime::createFromFormat('Y-m-d', (string) $value)) && $d->format('Y-m-d') === $value,
                    'time' => (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $value),
                    'confirmed' => ($input[$field . '_confirmation'] ?? null) === $value,
                    'regex' => (bool) preg_match((string) $param, (string) $value),
                    'array' => is_array($value),
                    'password' => mb_strlen((string) $value) >= 10 && preg_match('/[A-Za-z]/', $value) && preg_match('/\d/', $value),
                    'unique' => $this->unique((string) $value, (string) $param),
                    default => throw new \LogicException("Regla desconocida: $name"),
                };
                if (!$ok) {
                    $errors[$field] = str_replace(':p', (string) $param, self::MESSAGES[$name] ?? 'Valor inválido.');
                    break;
                }
            }
            if (!isset($errors[$field])) {
                $clean[$field] = match (true) {
                    in_array('int', $rulesList, true) => (int) $value,
                    in_array('rfc', $rulesList, true) => mb_strtoupper((string) $value),
                    in_array('phone', $rulesList, true) => preg_replace('/\D/', '', (string) $value),
                    in_array('email', $rulesList, true) => mb_strtolower((string) $value),
                    default => $value,
                };
            }
        }
        if ($errors) {
            $old = $input;
            unset($old['password'], $old['password_confirmation'], $old['current_password'], $old['_token']);
            throw new ValidationException($errors, $old);
        }
        return $clean;
    }

    private function unique(string $value, string $param): bool
    {
        $p = explode(',', $param);
        [$table, $column] = [$p[0], $p[1]];
        $sql = 'SELECT COUNT(*) FROM ' . Database::ident($table) . ' WHERE ' . Database::ident($column) . ' = :v';
        $params = ['v' => $value];
        if (!empty($p[2]) && $p[2] !== 'NULL') {
            $sql .= ' AND id <> :ignore';
            $params['ignore'] = (int) $p[2];
        }
        if (!empty($p[3])) {
            $sql .= ' AND ' . Database::ident($p[3]) . ' = :scope';
            $params['scope'] = (int) $p[4];
        }
        return (int) $this->db->value($sql, $params) === 0;
    }
}
