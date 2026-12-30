<?php
/**
 * Shared security policy for installable skin packages.
 *
 * This file is deliberately independent of the CMS bootstrap so build tools,
 * registry code, installers, and tests can all apply the same rules.
 *
 * SNAPSMACK_EOF_HEADER — preserve the canonical EOF marker below.
 */

const SNAPSMACK_SKIN_POLICY_VERSION = 2;

/** Build fail-closed manifest asset allowlists without loading the CMS runtime. */
function snapsmack_skin_policy_public_asset_handles(?string $authority_root=null): array {
    static $cache=[];$root=$authority_root!==null?rtrim($authority_root,'/\\'):dirname(__DIR__);
    if(isset($cache[$root]))return $cache[$root];
    $allowed=['scripts'=>[],'styles'=>[]];
    $catalog=json_decode((string)@file_get_contents($root.'/assets/ASSET-INVENTORY.json'),true);
    if(!is_array($catalog))return $cache[$root]=$allowed;
    $publicPaths=[];
    foreach(['javascript'=>'scripts','css'=>'styles'] as $group=>$bucket){foreach(($catalog[$group]??[]) as $entry){
        if(!is_array($entry)||($entry['scope']??'')!=='public'||!is_string($entry['file']??null))continue;
        $publicPaths[$entry['file']]=true;
        $allowed[$bucket]['asset:public:'.pathinfo($entry['file'],PATHINFO_FILENAME)]=true;
    }}
    $legacyPath=$root.'/core/manifest-inventory.php';
    $snapsmack_manifest_inventory_catalogue_mode=$authority_root!==null;
    $legacy=is_file($legacyPath)?include $legacyPath:[];
    foreach(($legacy['scripts']??[]) as $handle=>$entry){
        if(!is_string($handle)||!is_array($entry)||!is_string($entry['path']??null)||!isset($publicPaths[$entry['path']]))continue;
        if(isset($entry['css'])&&(!is_string($entry['css'])||!isset($publicPaths[$entry['css']])))continue;
        $allowed['scripts'][$handle]=true;
    }
    return $cache[$root]=$allowed;
}

function snapsmack_skin_policy_finding(string $file, int $line, string $type, string $excerpt): array {
    return [
        'file' => str_replace('\\', '/', $file),
        'line' => $line,
        'type' => $type,
        'severity' => 'block',
        'excerpt' => trim($excerpt),
    ];
}

function snapsmack_skin_policy_scan_php(string $path, string $rel): array {
    $source = @file_get_contents($path);
    if ($source === false) return [];
    $findings = [];
    if (!preg_match('/\A<\?php\s+defined\(\s*["\']SNAPSMACK_SKIN_RENDER["\']\s*\)\s*\|\|\s*exit\s*;/i', $source)) {
        $findings[] = snapsmack_skin_policy_finding($rel, 1, 'template-render-guard', 'Missing first-statement render guard.');
    }
    $tokens = token_get_all($source);
    $source_lines = preg_split('/\R/', $source);
    $line = 1;
    $dangerous_calls = [
        'header' => 'response-control', 'setcookie' => 'cookie-access',
        'session_start' => 'session-access', 'session_id' => 'session-access',
        'http_response_code' => 'response-control',
        'file_get_contents' => 'filesystem-access', 'file_put_contents' => 'filesystem-access',
        'fopen' => 'filesystem-access', 'unlink' => 'filesystem-access',
        'rename' => 'filesystem-access', 'copy' => 'filesystem-access',
        'mkdir' => 'filesystem-access', 'rmdir' => 'filesystem-access',
        'glob' => 'filesystem-access', 'scandir' => 'filesystem-access',
        'curl_init' => 'network-access', 'fsockopen' => 'network-access',
        'stream_socket_client' => 'network-access', 'mail' => 'network-access',
        'exec' => 'process-execution', 'shell_exec' => 'process-execution',
        'system' => 'process-execution', 'passthru' => 'process-execution',
        'proc_open' => 'process-execution', 'popen' => 'process-execution',
    ];
    $superglobals = [
        '$_GET', '$_POST', '$_REQUEST', '$_SERVER', '$_COOKIE', '$_SESSION',
        '$_FILES', '$_ENV', '$GLOBALS',
    ];

    foreach ($tokens as $token) {
        if (!is_array($token)) continue;
        [$id, $text, $token_line] = $token;
        $line = $token_line ?: $line;
        if ($id === T_VARIABLE) {
            if ($text === '$pdo') {
                $findings[] = snapsmack_skin_policy_finding($rel, $line, 'database-handle', $text);
            } elseif (in_array($text, $superglobals, true)) {
                $findings[] = snapsmack_skin_policy_finding($rel, $line, 'request-global', $text);
            }
        } elseif ($id === T_STRING) {
            $name = strtolower($text);
            if (isset($dangerous_calls[$name])) {
                $findings[] = snapsmack_skin_policy_finding($rel, $line, $dangerous_calls[$name], $text);
            } elseif (in_array($name, ['pdo', 'mysqli'], true)) {
                $findings[] = snapsmack_skin_policy_finding($rel, $line, 'database-api', $text);
            }
        } elseif (in_array($id, [T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE], true)) {
            $statement = (string)($source_lines[$line - 1] ?? '');
            $local_template = preg_match(
                '#\b(?:include|require)(?:_once)?\s*(?:\(\s*)?__DIR__\s*\.\s*["\']/[a-zA-Z0-9._-]+["\']#',
                $statement
            );
            $approved_core = preg_match(
                '#/core/(?:meta|footer|footer-scripts|community-component)\.php["\']#',
                $statement
            );
            if (!$local_template && !$approved_core) {
                $findings[] = snapsmack_skin_policy_finding($rel, $line, 'php-include', trim($text));
            }
        } elseif (in_array($id, [T_FUNCTION, T_CLASS, T_TRAIT, T_INTERFACE], true)) {
            $findings[] = snapsmack_skin_policy_finding($rel, $line, 'php-declaration', trim($text));
        } elseif ($id === T_EVAL) {
            $findings[] = snapsmack_skin_policy_finding($rel, $line, 'dynamic-execution', trim($text));
        } elseif ($id === T_CONSTANT_ENCAPSED_STRING
            && preg_match('/\b(?:SELECT|INSERT|UPDATE|DELETE|REPLACE|ALTER|CREATE|DROP)\b[\s\S]*\b(?:FROM|INTO|TABLE|SET|VALUES)\b/i', $text)) {
            $findings[] = snapsmack_skin_policy_finding($rel, $line, 'sql-statement', substr($text, 0, 160));
        }
    }
    return $findings;
}

/** Reject state mutation during skin rendering, including legacy skins. */
function snapsmack_skin_policy_scan_mutations(string $path, string $rel): array {
    $source = @file_get_contents($path);
    if ($source === false) return [];
    $findings = [];
    $mutators = array_fill_keys([
        'file_put_contents', 'fwrite', 'fputs', 'ftruncate', 'unlink', 'rename',
        'copy', 'mkdir', 'rmdir', 'touch', 'chmod', 'chown', 'chgrp', 'symlink',
        'link', 'setcookie', 'setrawcookie', 'session_start', 'session_regenerate_id',
        'session_destroy', 'exec', 'shell_exec', 'system', 'passthru', 'proc_open',
        'popen', 'mail',
    ], true);
    foreach (token_get_all($source) as $token) {
        if (!is_array($token)) continue;
        [$id, $text, $line] = $token;
        if ($id === T_STRING && isset($mutators[strtolower($text)])) {
            $findings[] = snapsmack_skin_policy_finding($rel, $line, 'render-time-mutation', $text);
        } elseif ($id === T_CONSTANT_ENCAPSED_STRING
            && preg_match('/\b(?:INSERT\s+INTO|UPDATE\s+[`a-z_]|DELETE\s+FROM|REPLACE\s+INTO|ALTER\s+TABLE|CREATE\s+TABLE|DROP\s+TABLE|TRUNCATE\s+TABLE)\b/i', $text)) {
            $findings[] = snapsmack_skin_policy_finding($rel, $line, 'render-time-mutation', substr($text, 0, 160));
        }
    }
    return $findings;
}

/**
 * Schema-v2 templates use a deliberately tiny PHP language. This is a policy
 * validator, not a sandbox: files that do not match the complete allowlist are
 * refused rather than searched for a list of known-dangerous calls.
 */
function snapsmack_skin_policy_scan_template_v2(string $path, string $rel): array {
    $source = @file_get_contents($path);
    if ($source === false) return [snapsmack_skin_policy_finding($rel, 0, 'template-unreadable', '')];
    if (!preg_match('/\A<\?php\s+defined\(\s*["\']SNAPSMACK_SKIN_RENDER["\']\s*\)\s*\|\|\s*exit\s*;/i', $source)) {
        return [snapsmack_skin_policy_finding($rel, 1, 'template-render-guard', 'Missing first-statement render guard.')];
    }

    $tokens = token_get_all($source);
    $loop_variables = [];
    $in_foreach_header = false;
    $after_as = false;
    foreach ($tokens as $token) {
        if (!is_array($token)) {
            if ($in_foreach_header && ($token === ':' || $token === '{')) {
                $in_foreach_header = false;
                $after_as = false;
            }
            continue;
        }
        if ($token[0] === T_FOREACH) $in_foreach_header = true;
        elseif ($in_foreach_header && $token[0] === T_AS) $after_as = true;
        elseif ($in_foreach_header && $after_as && $token[0] === T_VARIABLE) $loop_variables[$token[1]] = true;
    }

    $allowed_variables = ['$view' => true] + $loop_variables;
    $helpers = array_fill_keys([
        'defined', 'snap_escape_html', 'snap_escape_attr', 'snap_escape_url',
        'snap_render_html', 'snap_render_component', 'snap_asset_url', 'snap_route_url',
    ], true);
    $allowed_ids = array_fill_keys([
        T_OPEN_TAG, T_CLOSE_TAG, T_OPEN_TAG_WITH_ECHO, T_INLINE_HTML,
        T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_ECHO,
        T_FOREACH, T_ENDFOREACH, T_AS, T_IF, T_ELSEIF, T_ELSE, T_ENDIF,
        T_ISSET, T_EMPTY, T_EXIT, T_LNUMBER, T_DNUMBER, T_CONSTANT_ENCAPSED_STRING,
        T_BOOLEAN_AND, T_BOOLEAN_OR, T_LOGICAL_AND, T_LOGICAL_OR,
        T_IS_EQUAL, T_IS_NOT_EQUAL, T_IS_IDENTICAL, T_IS_NOT_IDENTICAL,
        T_IS_SMALLER_OR_EQUAL, T_IS_GREATER_OR_EQUAL, T_COALESCE, T_DOUBLE_ARROW,
    ], true);
    $allowed_chars = array_fill_keys(str_split('()[],:;?!<>'), true);
    $lines = preg_split('/\R/', $source);
    $findings = [];
    $reported = [];
    $output_helpers = array_fill_keys([
        'snap_escape_html', 'snap_escape_attr', 'snap_escape_url',
        'snap_render_html', 'snap_render_component', 'snap_asset_url', 'snap_route_url',
    ], true);
    $current_line = 1;
    foreach ($tokens as $index => $token) {
        if (!is_array($token)) {
            if ($token === '.') {
                $statement = trim((string)($lines[$current_line - 1] ?? ''));
                if (preg_match('#^<\?php\s+(?:include|require)(?:_once)?\s+__DIR__\s*\.\s*["\']/[a-zA-Z0-9._-]+\.php["\']\s*;\s*(?:\?>)?$#', $statement)) {
                    continue;
                }
            }
            if (!isset($allowed_chars[$token])) {
                $key = 'char:' . $token;
                if (!isset($reported[$key])) {
                    $findings[] = snapsmack_skin_policy_finding($rel, 0, 'template-token', $token);
                    $reported[$key] = true;
                }
            }
            continue;
        }
        [$id, $text, $line] = $token;
        $current_line = $line;
        if ($id === T_ECHO || $id === T_OPEN_TAG_WITH_ECHO) {
            $next = null;
            for ($look = $index + 1; $look < count($tokens); $look++) {
                if (is_array($tokens[$look]) && in_array($tokens[$look][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) continue;
                $next = $tokens[$look];
                break;
            }
            $safe_output = is_array($next) && $next[0] === T_STRING
                && isset($output_helpers[strtolower($next[1])]);
            if (!$safe_output) {
                $findings[] = snapsmack_skin_policy_finding($rel, $line, 'template-unescaped-output', trim($text));
            }
        }
        if ($id === T_VARIABLE) {
            if (!isset($allowed_variables[$text])) {
                $findings[] = snapsmack_skin_policy_finding($rel, $line, 'template-variable', $text);
            }
            continue;
        }
        if ($id === T_STRING) {
            $name = strtolower($text);
            if (!isset($helpers[$name]) && !in_array($name, ['true', 'false', 'null'], true)) {
                $findings[] = snapsmack_skin_policy_finding($rel, $line, 'template-call', $text);
            }
            continue;
        }
        if (in_array($id, [T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE, T_DIR], true)) {
            $statement = trim((string)($lines[$line - 1] ?? ''));
            if (!preg_match('#^<\?php\s+(?:include|require)(?:_once)?\s+__DIR__\s*\.\s*["\']/[a-zA-Z0-9._-]+\.php["\']\s*;\s*(?:\?>)?$#', $statement)) {
                $findings[] = snapsmack_skin_policy_finding($rel, $line, 'template-include', $statement);
            }
            continue;
        }
        if (!isset($allowed_ids[$id])) {
            $name = token_name($id);
            $key = $line . ':' . $name;
            if (!isset($reported[$key])) {
                $findings[] = snapsmack_skin_policy_finding($rel, $line, 'template-token', $name);
                $reported[$key] = true;
            }
        }
    }
    return $findings;
}

function snapsmack_skin_policy_scan_markup(string $path, string $rel): array {
    $source = @file_get_contents($path);
    if ($source === false) return [];
    $checks = [
        'inline-event-handler' => '/\son[a-z]{2,}\s*=\s*["\']/i',
        'javascript-uri' => '/javascript\s*:/i',
        'active-embed' => '/<\s*(?:iframe|object|embed)\b/i',
        'inline-script' => '/<\s*script\b(?![^>]*\bsrc\s*=)[^>]*>/i',
        'remote-script' => '/<\s*script\b[^>]*\bsrc\s*=\s*["\'](?:https?:)?\/\//i',
        'direct-script-tag' => '/<\s*script\b[^>]*\bsrc\s*=/i',
    ];
    $findings = [];
    foreach (preg_split('/\R/', $source) as $offset => $line) {
        foreach ($checks as $type => $pattern) {
            if (preg_match($pattern, $line)) {
                $findings[] = snapsmack_skin_policy_finding($rel, $offset + 1, $type, $line);
            }
        }
    }
    return $findings;
}

/**
 * SVG in a skin package is read as XML before it is accepted (SECAUDIT 063 B).
 * It must parse, have an <svg> root, and carry nothing that can run or reach
 * out: no DOCTYPE or entity declarations, no script, no on* handler, no
 * javascript: or other script URI, no external reference, and no embedded
 * foreign content. Parsing never loads a DTD, an entity or the network.
 */
function snapsmack_skin_policy_scan_svg(string $path, string $rel): array {
    $source = @file_get_contents($path);
    if ($source === false) return [snapsmack_skin_policy_finding($rel, 0, 'svg-unreadable', 'The SVG could not be read.')];
    if (preg_match('/<!\s*(?:DOCTYPE|ENTITY)/i', $source)) {
        return [snapsmack_skin_policy_finding($rel, 0, 'svg-doctype', 'SVG files may not declare a DOCTYPE or entities.')];
    }
    $previous = libxml_use_internal_errors(true);
    $doc = new DOMDocument();
    $loaded = $source !== '' && $doc->loadXML($source, LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if (!$loaded || $doc->documentElement === null) {
        return [snapsmack_skin_policy_finding($rel, 0, 'svg-malformed', 'The SVG is not well-formed XML.')];
    }
    $findings = [];
    if (strtolower($doc->documentElement->localName) !== 'svg') {
        $findings[] = snapsmack_skin_policy_finding($rel, 0, 'svg-root', 'The root element must be <svg>.');
    }
    $banned = ['script', 'foreignobject', 'iframe', 'object', 'embed', 'handler', 'listener'];
    foreach ($doc->getElementsByTagName('*') as $el) {
        $name = strtolower($el->localName);
        if (in_array($name, $banned, true)) {
            $findings[] = snapsmack_skin_policy_finding($rel, $el->getLineNo(), 'svg-active-element', '<' . $el->nodeName . '>');
        }
        foreach ($el->attributes ?? [] as $attr) {
            $aname = strtolower($attr->localName);
            $value = preg_replace('/[\x00-\x20]+/', '', strtolower((string)$attr->value));
            if (str_starts_with($aname, 'on')) {
                $findings[] = snapsmack_skin_policy_finding($rel, $el->getLineNo(), 'svg-event-handler', $attr->nodeName);
            } elseif (preg_match('/^(?:javascript|vbscript|data:text\/html)/', $value)
                || str_contains($value, 'javascript:')) {
                $findings[] = snapsmack_skin_policy_finding($rel, $el->getLineNo(), 'svg-script-uri', $attr->nodeName);
            } elseif (($aname === 'href' || $aname === 'src') && snapsmack_skin_policy_svg_remote($value)) {
                $findings[] = snapsmack_skin_policy_finding($rel, $el->getLineNo(), 'svg-external-reference', $attr->nodeName . '=' . $attr->value);
            } elseif ($aname !== 'xmlns' && preg_match_all('/url\s*\(\s*["\']?([^"\')\s]*)/i', (string)$attr->value, $um)
                && array_filter($um[1], 'snapsmack_skin_policy_svg_remote') !== []) {
                $findings[] = snapsmack_skin_policy_finding($rel, $el->getLineNo(), 'svg-external-reference', $attr->nodeName . '=' . $attr->value);
            }
        }
        $css = (string)$el->textContent;
        if ($name === 'style' && (preg_match('/@import/i', $css)
            || (preg_match_all('/url\s*\(\s*["\']?([^"\')\s]*)/i', $css, $sm) && array_filter($sm[1], 'snapsmack_skin_policy_svg_remote') !== []))) {
            $findings[] = snapsmack_skin_policy_finding($rel, $el->getLineNo(), 'svg-external-reference', 'style element: import or url()');
        }
    }
    return $findings;
}

/** A reference that leaves the package: any scheme (http:, ftp:, ...) or a
 *  protocol-relative //host, except an embedded data: image. Fragments (#id)
 *  and plain relative paths inside the package are not remote. */
function snapsmack_skin_policy_svg_remote(string $value): bool {
    $v = preg_replace('/[\x00-\x20]+/', '', strtolower($value));
    if ($v === '' || str_starts_with($v, '#')) return false;
    if (preg_match('/^data:image\/(?:png|jpe?g|gif|webp);/', $v)) return false;
    return str_starts_with($v, '//') || preg_match('/^[a-z][a-z0-9+.-]*:/', $v) === 1;
}

/** JSON in a skin package must be valid JSON (SECAUDIT 063 B). */
function snapsmack_skin_policy_scan_json(string $path, string $rel): array {
    $source = @file_get_contents($path);
    if ($source === false) return [snapsmack_skin_policy_finding($rel, 0, 'json-unreadable', 'The JSON could not be read.')];
    try {
        json_decode($source, false, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        return [snapsmack_skin_policy_finding($rel, 0, 'json-malformed', $e->getMessage())];
    }
    return [];
}

function snapsmack_skin_policy_scan_css(string $path, string $rel): array {
    $source = @file_get_contents($path);
    if ($source === false) return [];
    $findings = [];
    foreach (preg_split('/\R/', $source) as $offset => $line) {
        if (preg_match('/@import\s+(?:url\s*\()?\s*["\']?(?:https?:)?\/\//i', $line)
            || preg_match('/url\s*\(\s*["\']?(?:https?:)?\/\//i', $line)) {
            $findings[] = snapsmack_skin_policy_finding($rel, $offset + 1, 'remote-css-resource', $line);
        }
    }
    return $findings;
}

function snapsmack_skin_security_findings(string $skin_dir, ?string $authority_root=null): array {
    $skin_dir = rtrim(str_replace('\\', '/', $skin_dir), '/');
    if (!is_dir($skin_dir)) {
        return [snapsmack_skin_policy_finding('', 0, 'not-a-directory', $skin_dir)];
    }
    $findings = [];
    $manifest_path = $skin_dir . '/manifest.json';
    $manifest = json_decode((string)@file_get_contents($manifest_path), true);
    if (!is_array($manifest) || (int)($manifest['schema_version'] ?? 0) !== 2) {
        $findings[] = snapsmack_skin_policy_finding('manifest.json', 0, 'manifest-schema-version', 'Manifest schema version 2 is required.');
    } else {
        foreach (['cms_controller', 'view_model', 'templates', 'security_policy'] as $required) {
            if (!isset($manifest[$required]) || $manifest[$required] === '' || $manifest[$required] === []) {
                $findings[] = snapsmack_skin_policy_finding('manifest.json', 0, 'manifest-contract', "Missing {$required}");
            }
        }
        if ((int)($manifest['security_policy'] ?? 0) !== SNAPSMACK_SKIN_POLICY_VERSION) {
            $findings[] = snapsmack_skin_policy_finding('manifest.json', 0, 'manifest-policy-version', 'Unsupported or missing security policy version.');
        }
        foreach (($manifest['templates'] ?? []) as $template) {
            if (!is_string($template) || !preg_match('/^[a-zA-Z0-9._-]+\.php$/', $template)) {
                $findings[] = snapsmack_skin_policy_finding('manifest.json', 0, 'manifest-template-path', (string)$template);
            }
        }
        $assetHandles=snapsmack_skin_policy_public_asset_handles($authority_root);
        foreach(['require_scripts'=>'scripts','require_styles'=>'styles'] as $field=>$bucket){
            if(isset($manifest[$field])&&!is_array($manifest[$field])){
                $findings[]=snapsmack_skin_policy_finding('manifest.json',0,'manifest-asset-declaration',"{$field} must be an array");
                continue;
            }
            foreach(($manifest[$field]??[]) as $handle){
                if(!is_string($handle)||!isset($assetHandles[$bucket][$handle]))$findings[]=snapsmack_skin_policy_finding('manifest.json',0,'manifest-asset-handle',(string)$handle);
            }
        }
    }
    $declared_templates = [];
    if (is_array($manifest['templates'] ?? null)) {
        foreach ($manifest['templates'] as $template) if (is_string($template)) $declared_templates[$template] = true;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($skin_dir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        $path = str_replace('\\', '/', $file->getPathname());
        $rel = ltrim(substr($path, strlen($skin_dir)), '/');
        if ($file->isLink()) {
            $findings[] = snapsmack_skin_policy_finding($rel, 0, 'package-symlink', 'Skin packages may not contain symlinks.');
            continue;
        }
        if (!$file->isFile()) continue;
        $ext = strtolower($file->getExtension());
        $base = strtolower($file->getBasename());
        if (in_array($base, ['.htaccess', '.user.ini', 'web.config'], true)) {
            $findings[] = snapsmack_skin_policy_finding($rel, 0, 'server-configuration', 'Skin packages may not alter web-server configuration.');
            continue;
        }
        if (in_array($ext, ['php3','php4','php5','php7','php8','phar','phps','pht','phtm','phtmls','shtml','cgi','pl'], true)) {
            $findings[] = snapsmack_skin_policy_finding($rel, 0, 'executable-file-type', $ext);
            continue;
        }
        if ($ext === 'js') {
            $findings[] = snapsmack_skin_policy_finding($rel, 0, 'bundled-javascript', 'Skin packages may not ship JavaScript.');
            continue;
        }
        if ($ext === 'php' || $ext === 'phtml' || $ext === 'inc') {
            if (!isset($declared_templates[$rel])) {
                $findings[] = snapsmack_skin_policy_finding($rel, 0, 'undeclared-php-template', 'Every PHP file must be a manifest-declared presentation template.');
            }
            array_push($findings, ...snapsmack_skin_policy_scan_mutations($path, $rel));
            if (is_array($manifest) && (int)($manifest['schema_version'] ?? 0) === 2) {
                array_push($findings, ...snapsmack_skin_policy_scan_template_v2($path, $rel));
            } else {
                array_push($findings, ...snapsmack_skin_policy_scan_php($path, $rel));
            }
            array_push($findings, ...snapsmack_skin_policy_scan_markup($path, $rel));
        } elseif ($ext === 'html' || $ext === 'htm') {
            array_push($findings, ...snapsmack_skin_policy_scan_markup($path, $rel));
        } elseif ($ext === 'css') {
            array_push($findings, ...snapsmack_skin_policy_scan_css($path, $rel));
        } elseif ($ext === 'svg') {
            array_push($findings, ...snapsmack_skin_policy_scan_svg($path, $rel));
        } elseif ($ext === 'json') {
            array_push($findings, ...snapsmack_skin_policy_scan_json($path, $rel));
        }
    }
    usort($findings, static fn(array $a, array $b): int =>
        [$a['file'], $a['line'], $a['type']] <=> [$b['file'], $b['line'], $b['type']]
    );
    return $findings;
}

function snapsmack_skin_security_strict(string $skin_dir): bool {
    $manifest_path = rtrim($skin_dir, '/\\') . '/manifest.json';
    $manifest = json_decode((string)@file_get_contents($manifest_path), true);
    return is_array($manifest) && (int)($manifest['schema_version'] ?? 0) === 2;
}

function snapsmack_skin_security_gate(string $skin_dir, ?string $authority_root=null): array {
    return snapsmack_skin_security_findings($skin_dir, $authority_root);
}

// ===== SNAPSMACK EOF =====
