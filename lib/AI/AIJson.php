<?php
/**
 * Turning model output into data the database will accept.
 *
 * Models are asked for strict JSON and mostly comply, but "mostly" is not a
 * contract: they wrap it in prose, fence it as markdown, prefix it with a
 * <think> block, or return 85 where the column wants an integer. This class
 * does the recovery (extract) and the contract (validate); anything that fails
 * both is rejected by AIService and replaced with a stored safe default.
 */
declare(strict_types=1);

final class AIJson
{
    /** Pull the first well-formed JSON value out of a model reply. */
    public static function extract(string $raw): ?array
    {
        $s = trim($raw);
        if ($s === '') return null;

        // Reasoning traces some models inline in the content.
        $s = preg_replace('~<(think|thinking|reasoning)>.*?</\1>~is', '', $s) ?? $s;
        // An unclosed trace means the model ran out of budget mid-thought.
        $s = preg_replace('~<(think|thinking|reasoning)>.*$~is', '', $s) ?? $s;

        // ```json ... ``` fences.
        if (preg_match('~```(?:json)?\s*(.+?)```~is', $s, $m)) $s = $m[1];

        $s = trim($s);
        if ($s === '') return null;

        $direct = json_decode($s, true);
        if (is_array($direct)) return $direct;

        // Otherwise scan for the first balanced { } or [ ], ignoring braces
        // inside strings so an embedded "}" in an explanation cannot end it early.
        foreach ([['{', '}'], ['[', ']']] as [$open, $close]) {
            $start = strpos($s, $open);
            if ($start === false) continue;

            $depth = 0; $inStr = false; $esc = false;
            for ($i = $start, $n = strlen($s); $i < $n; $i++) {
                $c = $s[$i];
                if ($esc)              { $esc = false; continue; }
                if ($c === '\\')       { $esc = true;  continue; }
                if ($c === '"')        { $inStr = !$inStr; continue; }
                if ($inStr)            { continue; }
                if ($c === $open)      { $depth++; }
                elseif ($c === $close) {
                    $depth--;
                    if ($depth === 0) {
                        $slice = substr($s, $start, $i - $start + 1);
                        $val   = json_decode($slice, true);
                        if (!is_array($val)) $val = json_decode(self::repair($slice), true);
                        if (is_array($val)) return $val;
                        break;
                    }
                }
            }
        }
        return null;
    }

    /** Cheap fixes for the two malformations models actually produce. */
    private static function repair(string $s): string
    {
        $s = preg_replace('~,\s*([}\]])~', '$1', $s) ?? $s;   // trailing commas
        return str_replace(["\u{201C}", "\u{201D}", "\u{2018}", "\u{2019}"], ['"', '"', "'", "'"], $s);
    }

    /**
     * Validate and coerce against a declared schema.
     *
     * Node shapes:
     *   ['type'=>'string',  'max'=>200, 'required'=>true, 'default'=>'']
     *   ['type'=>'int'|'float', 'min'=>0, 'max'=>100]
     *   ['type'=>'bool']
     *   ['type'=>'enum',   'values'=>['A','B'], 'ci'=>true]
     *   ['type'=>'array',  'of'=><node>, 'min_items'=>1, 'max_items'=>20]
     *   ['type'=>'object', 'fields'=>['name'=><node>, ...]]
     *
     * @return array{ok:bool,value:mixed,errors:array<string>}
     */
    public static function validate(mixed $value, array $schema, string $path = '$'): array
    {
        $errors = [];
        $out    = self::walk($value, $schema, $path, $errors);
        return ['ok' => $errors === [], 'value' => $out, 'errors' => $errors];
    }

    private static function walk(mixed $v, array $node, string $path, array &$errors): mixed
    {
        $type     = $node['type'] ?? 'string';
        $required = (bool)($node['required'] ?? false);

        if ($v === null || $v === '') {
            if ($required) { $errors[] = "$path is missing"; return null; }
            return $node['default'] ?? self::blank($type);
        }

        switch ($type) {
            case 'string':
                if (is_array($v)) $v = implode(' ', array_map('strval', array_filter($v, 'is_scalar')));
                if (!is_scalar($v)) { $errors[] = "$path is not text"; return $node['default'] ?? ''; }
                $s = trim((string)$v);
                if (isset($node['max'])) $s = mb_substr($s, 0, (int)$node['max']);
                if ($required && $s === '') { $errors[] = "$path is empty"; return null; }
                return $s;

            case 'int':
            case 'float':
                if (is_string($v) && is_numeric(trim($v))) $v = trim($v);
                if (!is_numeric($v)) { $errors[] = "$path is not a number"; return $node['default'] ?? 0; }
                $n = $type === 'int' ? (int)round((float)$v) : (float)$v;
                if (isset($node['min'])) $n = max($node['min'], $n);
                if (isset($node['max'])) $n = min($node['max'], $n);
                return $n;

            case 'bool':
                return filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool)$v;

            case 'enum':
                $allowed = $node['values'] ?? [];
                $s = trim((string)$v);
                foreach ($allowed as $a) {
                    if ($s === $a || strcasecmp($s, (string)$a) === 0) return $a;
                }
                $errors[] = "$path is '" . mb_substr($s, 0, 40) . "', not one of " . implode('/', $allowed);
                return $node['default'] ?? ($allowed[0] ?? null);

            case 'array':
                if (!is_array($v)) { $errors[] = "$path is not a list"; return $node['default'] ?? []; }
                // Models sometimes wrap the list in a single-key object.
                if (self::isAssoc($v)) {
                    $firstList = null;
                    foreach ($v as $inner) if (is_array($inner)) { $firstList = $inner; break; }
                    if ($firstList === null) { $errors[] = "$path is not a list"; return []; }
                    $v = $firstList;
                }
                $items = [];
                foreach (array_values($v) as $i => $item) {
                    $sub  = [];
                    $val  = self::walk($item, $node['of'] ?? ['type' => 'string'], "$path[$i]", $sub);
                    // One bad row must not throw away a good batch.
                    if ($sub === []) $items[] = $val;
                }
                if (isset($node['max_items'])) $items = array_slice($items, 0, (int)$node['max_items']);
                if (count($items) < (int)($node['min_items'] ?? 0)) {
                    $errors[] = "$path has " . count($items) . ' usable items, needs '
                              . (int)$node['min_items'];
                }
                return $items;

            case 'object':
                if (!is_array($v) || !self::isAssoc($v)) {
                    // A bare list where an object was expected: take the first entry.
                    if (is_array($v) && isset($v[0]) && is_array($v[0])) { $v = $v[0]; }
                    else { $errors[] = "$path is not an object"; return $node['default'] ?? []; }
                }
                $obj = [];
                foreach (($node['fields'] ?? []) as $key => $child) {
                    $obj[$key] = self::walk($v[$key] ?? null, $child, "$path.$key", $errors);
                }
                return $obj;
        }
        $errors[] = "$path has unknown type '$type'";
        return null;
    }

    private static function blank(string $type): mixed
    {
        return match ($type) {
            'int'    => 0,
            'float'  => 0.0,
            'bool'   => false,
            'array'  => [],
            'object' => [],
            default  => '',
        };
    }

    private static function isAssoc(array $a): bool
    {
        return $a !== [] && array_keys($a) !== range(0, count($a) - 1);
    }
}
