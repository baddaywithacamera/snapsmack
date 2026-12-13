<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/** Match static engine hooks against the names of installed repository skins. */
function snapsmack_engine_skin_identities(string $root): array
{
    $slugs = $names = [];
    foreach (glob($root . '/skins/*/manifest.json') ?: [] as $manifest) {
        $slugs[] = preg_quote(basename(dirname($manifest)), '~');
        $info = json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
        if (!empty($info['name'])) $names[] = preg_quote($info['name'], '~');
    }
    if ($slugs === []) throw new RuntimeException('No skins found for the engine skin-identity scan.');

    $slug = '(?:' . implode('|', $slugs) . ')';
    // Existing shortened selectors are identities too. Match their full
    // prefix so a generic word shared by several skins does not count.
    $token = '(?:' . $slug . '(?:-[a-z0-9_-]+)?|(?:au-aurora|pa-parade|pg)-[a-z0-9_-]+)';
    $domTokens = '~\A' . $token . '(?:\s+' . $token . ')*\z~i';
    $namespace = '~\A' . $token . ':[a-z0-9_-]*\z~i';
    $hooks = '~(?:[.#]|(?<![a-z0-9_-])data-)' . $token . '(?![a-z0-9_-])~i';
    $attributePattern = '~\[(?:class|id|data-skin)\s*[*|^$\~]?=\s*["\']?(' . $token . ')["\']?\s*\]~i';
    $literal = '~\A' . $token . '\z~i';
    // These static hooks are used by multiple skins and describe a scrolling
    // region, not the identity of the SCROLL skin. scroll-to is a UI action.
    $shared = ['#scroll-stage', '.scroll-wall', '.scroll-wall-sentinel',
        'DOM literal scroll-wall-sentinel', 'DOM literal scroll-to'];
    $credit = '~\A(?:THEME:\s*)?(?:' . implode('|', $names) . ')(?:\s+\d{4})?\z~iu';

    // Keep quoted strings and template text separately from comments and code.
    $lex = <<<'REGEX'
~\/\/[^\r\n]*|\/\*.*?\*\/|"(?<double>(?:[^"\\]++|\\.)*+)"|'(?<single>(?:[^'\\]++|\\.)*+)'|\x60(?<template>(?:[^\x60\\]++|\\.)*+)\x60~s
REGEX;
    $files = [...(glob($root . '/assets/js/ss-engine-*.js') ?: []),
              ...(glob($root . '/assets/css/ss-engine-*.css') ?: [])];
    $violations = [];
    foreach ($files as $file) {
        $source = file_get_contents($file);
        if ($source === false) throw new RuntimeException("Cannot read engine: {$file}");
        $relative = str_replace('\\', '/', substr($file, strlen($root) + 1));
        $findings = [];
        $scan = static function (string $subject) use ($hooks, $attributePattern, &$findings): void {
            preg_match_all($hooks, $subject, $matches);
            foreach ($matches[0] as $match) $findings[] = strtolower($match);
            preg_match_all($attributePattern, $subject, $matches);
            foreach ($matches[1] as $match) $findings[] = 'selector attribute ' . strtolower($match);
        };

        $isCss = str_ends_with($file, '.css');
        if ($isCss) {
            $source = preg_replace('~/\*.*?\*/~s', '', $source);
            preg_match_all('~(?:^|(?<=[{}]))\s*([^{}]+)\{~s', $source, $rules);
            foreach ($rules[1] as $rule) $scan($rule);
        }

        preg_match_all($lex, $source, $strings, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        foreach ($strings as $string) {
            $value = $string['double'][0] ?? $string['single'][0] ?? $string['template'][0] ?? null;
            if ($value === null) continue;
            $text = stripcslashes($value);
            if (!$isCss) {
                $scan($text);
                if (preg_match($namespace, $text)) {
                    $findings[] = 'namespaced hook ' . strtolower($text);
                }
                $prefix = substr($source, max(0, $string[0][1] - 90), min(90, $string[0][1]));
                $domValue = preg_match('~(?:getElementById|classList\.(?:add|remove|toggle|contains|replace))\(\s*\z|\bclassName\s*=\s*\z~', $prefix);
                if (($domValue || str_contains($text, '-')) && preg_match($domTokens, $text)) {
                    foreach (preg_split('/\s+/', $text) as $part) {
                        $findings[] = 'DOM literal ' . strtolower($part);
                    }
                }
            }
            if (preg_match('/[A-Z]/', $text) && preg_match($credit, $text)) {
                $findings[] = 'skin label ' . mb_strtoupper($text, 'UTF-8');
            }
        }
        if (!$isCss) {
            $code = preg_replace($lex, ' ', $source);
            preg_match_all('~(?<![a-zA-Z0-9_$])ChaplinFilm(?![a-zA-Z0-9_$])~', $code, $globals);
            foreach ($globals[0] as $global) $findings[] = 'JS global ' . $global;
            // Aurora Wave derives a prefix from a regex naming both skins.
            $skinAlternation = '(?:aurora|parade)';
            $count = substr_count($code, $skinAlternation);
            for ($index = 0; $index < $count; $index++) {
                $findings[] = 'JS selector alternation ' . $skinAlternation;
            }
            preg_match_all('~\bdataset\.([A-Za-z][A-Za-z0-9]*)\b~', $code, $dataKeys);
            foreach ($dataKeys[1] as $key) {
                $attribute = strtolower(preg_replace('/([A-Z])/', '-$1', $key));
                if (preg_match($literal, $attribute)) $findings[] = 'data-' . $attribute;
            }
        }
        if ($findings !== []) {
            $counts = array_count_values(array_diff($findings, $shared));
            if ($counts === []) continue;
            ksort($counts);
            $violations[$relative] = $counts;
        }
    }
    ksort($violations);
    return $violations;
}

/** The existing debt is scoped to a specific file, token and occurrence count. */
function snapsmack_engine_skin_identity_errors(array $observed, array $expected): array
{
    $errors = [];
    foreach (array_unique([...array_keys($observed), ...array_keys($expected)]) as $file) {
        $current = $observed[$file] ?? [];
        $baseline = $expected[$file] ?? [];
        foreach (array_unique([...array_keys($current), ...array_keys($baseline)]) as $marker) {
            $before = $baseline[$marker] ?? 0;
            $after = $current[$marker] ?? 0;
            if ($after > $before) {
                $errors[] = "New skin-specific engine reference in {$file}: {$marker} (expected {$before}, found {$after}).";
            } elseif ($after < $before) {
                $errors[] = "Lower the existing engine exception for {$file}: {$marker} (expected {$before}, found {$after}).";
            }
        }
    }
    return $errors;
}

// ===== SNAPSMACK EOF =====
