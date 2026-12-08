<?php
declare(strict_types=1);

/**
 * Анализатор PHP-кода.
 * Красный  - синтаксическая или явная логическая ошибка
 * Жёлтый   - код работает, но рискованный / устаревший / подозрительный
 * Синий    - проблем не найдено
 */

const DEPRECATED = ['ereg', 'eregi', 'split', 'create_function', 'each', 'money_format'];
const DANGEROUS  = ['exec', 'system', 'shell_exec', 'passthru', 'popen', 'unserialize', 'extract'];
const DEBUG      = ['var_dump', 'print_r', 'var_export', 'phpinfo'];
const SUPERGLOBALS = ['$_GET', '$_POST', '$_REQUEST', '$_COOKIE', '$_SERVER', '$_FILES', '$_SESSION', '$_ENV', '$GLOBALS', '$this'];

/** Индекс закрывающей скобки для ( [ { на позиции $open */
function matchClose(array $sig, int $open): int
{
    $pairs = ['(' => ')', '[' => ']', '{' => '}'];
    $o = $sig[$open][1];
    $c = $pairs[$o] ?? $o;
    $d = 0;
    for ($j = $open, $n = count($sig); $j < $n; $j++) {
        [$id, $t] = $sig[$j];
        $isOpen = $t === $o && $id === null;
        if ($o === '{' && ($id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES)) $isOpen = true;
        if ($isOpen) { $d++; continue; }
        if ($t === $c && $id === null && --$d === 0) return $j;
    }
    return $n - 1;
}

function stmtEnd(array $sig, int $i): int
{
    for ($n = count($sig); $i < $n; $i++) {
        if ($sig[$i][0] === null && $sig[$i][1] === ';') return $i;
    }
    return $n - 1;
}

function stmtStart(array $sig, int $i): int
{
    for (; $i > 0; $i--) {
        if ($sig[$i][0] === null && in_array($sig[$i][1], [';', '{', '}'], true)) return $i + 1;
    }
    return 0;
}


/** Безопасный запуск внешней команды без shell-интерполяции. */
function runAnalyzerCommand(array $command, int $timeoutSeconds = 20): array
{
    $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = @proc_open($command, $spec, $pipes, __DIR__);
    if (!is_resource($proc)) return ['code' => -1, 'stdout' => '', 'stderr' => 'Не удалось запустить процесс'];
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $stdout = $stderr = '';
    $started = microtime(true);
    do {
        $stdout .= stream_get_contents($pipes[1]);
        $stderr .= stream_get_contents($pipes[2]);
        $status = proc_get_status($proc);
        if (!$status['running']) break;
        if (microtime(true) - $started > $timeoutSeconds) {
            proc_terminate($proc);
            $stderr .= "\nПревышено время ожидания внешнего анализатора";
            break;
        }
        usleep(20000);
    } while (true);
    $stdout .= stream_get_contents($pipes[1]);
    $stderr .= stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $closeCode = proc_close($proc);
    $code = isset($status['exitcode']) && $status['exitcode'] >= 0 ? $status['exitcode'] : $closeCode;
    return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
}

/** Запускает php -l и PHPStan, если он доступен на сервере. */
function runExternalAnalyzers(string $code): array
{
    $result = [];
    if (!function_exists('proc_open')) {
        return [['line' => 1, 'level' => 'warn', 'msg' => 'Внешние анализаторы отключены: на сервере запрещена функция proc_open()']];
    }
    $tmp = tempnam(sys_get_temp_dir(), 'php_analyzer_');
    if ($tmp === false) return [['line' => 1, 'level' => 'warn', 'msg' => 'Не удалось создать временный файл для внешней проверки']];
    try {
        if (file_put_contents($tmp, $code, LOCK_EX) === false) {
            return [['line' => 1, 'level' => 'warn', 'msg' => 'Не удалось записать временный файл для внешней проверки']];
        }
        $lint = runAnalyzerCommand([PHP_BINARY, '-l', $tmp]);
        if ($lint['code'] !== 0) {
            $message = trim($lint['stderr'] . "\n" . $lint['stdout']);
            if (preg_match('/on line (\d+)/i', $message, $m)) $line = (int)$m[1]; else $line = 1;
            $result[] = ['line' => $line, 'level' => 'error', 'msg' => 'php -l: ' . ($message ?: 'обнаружена синтаксическая ошибка')];
        }

        $base = __DIR__;
        $candidates = [
            $base . '/vendor/bin/phpstan',
            $base . '/vendor/bin/phpstan.phar',
            dirname($base) . '/vendor/bin/phpstan',
            dirname($base) . '/vendor/bin/phpstan.phar',
        ];
        $phpstan = null;
        foreach ($candidates as $candidate) if (is_file($candidate)) { $phpstan = $candidate; break; }
        if ($phpstan !== null) {
            $command = str_ends_with($phpstan, '.phar')
                ? [PHP_BINARY, $phpstan, 'analyse', '--no-progress', '--error-format=json', $tmp]
                : [PHP_BINARY, $phpstan, 'analyse', '--no-progress', '--error-format=json', $tmp];
            $stan = runAnalyzerCommand($command, 45);
            $json = json_decode($stan['stdout'], true);
            if (is_array($json) && isset($json['files']) && is_array($json['files'])) {
                foreach ($json['files'] as $fileInfo) {
                    foreach (($fileInfo['messages'] ?? []) as $message) {
                        $line = (int)($message['line'] ?? 1);
                        $text = (string)($message['message'] ?? 'PHPStan обнаружил проблему');
                        $result[] = ['line' => $line, 'level' => 'warn', 'msg' => 'PHPStan: ' . $text];
                    }
                }
            } elseif (trim($stan['stderr']) !== '' || $stan['code'] !== 0) {
                $detail = trim($stan['stderr'] . "\n" . $stan['stdout']);
                $result[] = ['line' => 1, 'level' => 'warn', 'msg' => 'PHPStan не смог выполнить анализ: ' . substr($detail ?: 'неизвестная ошибка', 0, 500)];
            }
        } else {
            $result[] = ['line' => 1, 'level' => 'warn', 'msg' => 'PHPStan не найден. Для расширенной проверки установите его через Composer: composer require --dev phpstan/phpstan'];
        }
    } finally {
        @unlink($tmp);
    }
    return $result;
}

/** Несложные локальные проверки по токенам; намеренно не заменяют AST-анализ. */
function runExtraTokenChecks(array $sig, callable $add): void
{
    $n = count($sig);
    for ($i = 0; $i < $n; $i++) {
        [$id, $text, $line] = $sig[$i];
        $prev = $sig[$i - 1][1] ?? '';
        $next = $sig[$i + 1][1] ?? '';

        // Явное деление или остаток от деления на числовой ноль.
        if (($text === '/' || $text === '%') && in_array($next, ['0', '0.0', '0e0', '0E0'], true)) {
            $add($line, 'error', 'Деление на ноль: справа от оператора указано нулевое значение');
        }

        // Пустые тела в форме if (...); / while (...); и аналогичных конструкциях.
        if (in_array($id, [T_IF, T_ELSEIF, T_WHILE, T_FOR, T_FOREACH], true) && $next === '(') {
            $depth = 0; $close = null;
            for ($j = $i + 1; $j < $n; $j++) {
                if ($sig[$j][1] === '(') $depth++;
                if ($sig[$j][1] === ')' && --$depth === 0) { $close = $j; break; }
            }
            if ($close !== null && in_array($sig[$close + 1][1] ?? '', [';', ''], true)) {
                $add($line, 'warn', 'Управляющая конструкция имеет пустое тело');
            }
        }

        // Присваивание внутри условия часто является ошибкой; сравнение не затрагивается.
        if ($id === T_IF && $next === '(') {
            $depth = 0;
            for ($j = $i + 1; $j < $n; $j++) {
                if ($sig[$j][1] === '(') $depth++;
                elseif ($sig[$j][1] === ')') { $depth--; if ($depth === 0) break; }
                elseif ($depth > 0 && $sig[$j][1] === '=' && !in_array($sig[$j - 1][1] ?? '', ['=', '!', '<', '>'], true)
                    && !in_array($sig[$j + 1][1] ?? '', ['=', '>'], true)) {
                    $add($sig[$j][2], 'warn', 'В условии if найдено присваивание =. Проверьте, не должно ли здесь быть == или ===');
                }
            }
        }

        // Пустой блок у управляющей конструкции.
        if ($text === '{' && ($sig[$i + 1][1] ?? '') === '}') {
            $before = $sig[$i - 1][0] ?? null;
            if (in_array($before, [T_ELSE, T_TRY, T_FINALLY, T_DO], true)) {
                $add($line, 'warn', 'Пустое тело управляющей конструкции');
            }
        }

        // Проверка простых случаев дублирования строковых ключей в коротком массиве.
        if ($text === '[') {
            $depth = 1; $end = null; $keys = [];
            for ($j = $i + 1; $j < $n; $j++) {
                if ($sig[$j][1] === '[') $depth++;
                elseif ($sig[$j][1] === ']' && --$depth === 0) { $end = $j; break; }
                if ($depth === 1 && $sig[$j][0] === T_DOUBLE_ARROW) {
                    $key = $sig[$j - 1][1] ?? '';
                    $keyId = $sig[$j - 1][0] ?? null;
                    if ($keyId === T_CONSTANT_ENCAPSED_STRING || $keyId === T_LNUMBER) {
                        $normalized = trim($key, "'\"");
                        if (isset($keys[$normalized])) $add($sig[$j - 1][2], 'warn', "Повторяющийся ключ массива: {$key}. Предыдущее значение будет перезаписано");
                        $keys[$normalized] = true;
                    }
                }
            }
        }

        // Недостижимые простые инструкции после return/throw/exit до конца текущего блока.
        if (in_array($id, [T_RETURN, T_THROW, T_EXIT], true)) {
            for ($j = $i + 1; $j < $n; $j++) {
                if ($sig[$j][1] === '}') break;
                if ($sig[$j][0] === T_STRING || $sig[$j][0] === T_VARIABLE || $sig[$j][0] === T_ECHO) {
                    $add($sig[$j][2], 'warn', 'Возможно, недостижимый код после return/throw/exit');
                    break;
                }
                if ($sig[$j][1] === ';' && ($sig[$j + 1][1] ?? '') === '}') break;
            }
        }
    }
}

function analyze(string $code): array
{
    $offset = 0;
    if (!preg_match('/^\s*<\?(php|=)/i', $code)) {
        $code = "<?php\n" . $code;
        $offset = 1;
    }
    $total = substr_count($code, "\n") + 1 - $offset;
    $issues = []; // line => ['level' => 'error|warn', 'msgs' => []]

    $add = function (int $line, string $level, string $msg) use (&$issues, $offset, $total) {
        $line = max(1, min($line - $offset, $total));
        $cur = $issues[$line]['level'] ?? '';
        $issues[$line]['level'] = ($cur === 'error' || $level === 'error') ? 'error' : 'warn';
        foreach ($issues[$line]['msgs'] ?? [] as [, $old]) { if ($old === $msg) return; }
        $issues[$line]['msgs'][] = [$level, $msg];
    };

    // 1. Синтаксические ошибки (красный)
    try {
        token_get_all($code, TOKEN_PARSE);
    } catch (ParseError $e) {
        $add($e->getLine(), 'error', $e->getMessage());
    }

    // 2. Токены без пробелов и комментариев
    $tokens = []; $line = 1;
    foreach (token_get_all($code) as $t) {
        if (is_array($t)) {
            $tokens[] = [$t[0], $t[1], $t[2]];
            $line = $t[2] + substr_count($t[1], "\n");
        } else {
            $tokens[] = [null, $t, $line];
            $line += substr_count($t, "\n");
        }
    }
    $sig = array_values(array_filter($tokens, fn($t) => !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));

    // 3. Имя функции, в которой находится каждый токен
    $fnAt = []; $depth = 0; $stack = []; $pending = null;
    foreach ($sig as $i => [$id, $text]) {
        if ($id === T_FUNCTION) {
            $nx = $sig[$i + 1] ?? null;
            $pending = ($nx && $nx[0] === T_STRING) ? $nx[1] : null;
        }
        if ($id === null && $text === ';') $pending = null;
        $isOpen = ($id === null && $text === '{') || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES;
        if ($isOpen) {
            $depth++;
            if ($pending !== null) { $stack[] = [$pending, $depth]; $pending = null; }
        }
        $fnAt[$i] = $stack ? end($stack)[0] : '';
        if ($id === null && $text === '}') {
            if ($stack && end($stack)[1] === $depth) array_pop($stack);
            $depth--;
        }
    }

    // 4. Общие факты о файле
    $hasFlock = $hasGet = $hasIntCast = false;
    foreach ($sig as [$id, $text]) {
        if ($id === T_STRING && strtolower($text) === 'flock') $hasFlock = true;
        if ($id === T_STRING && strtolower($text) === 'file_get_contents') $hasGet = true;
        if ($id === T_INT_CAST || ($id === T_STRING && strtolower($text) === 'intval')) $hasIntCast = true;
    }
    $keyedById = (bool)preg_match('/\[\s*\$\w+\s*\[\s*[\'"]id[\'"]\s*\]\s*\]\s*=/', $code)
        || (bool)preg_match('/array_column\([^;]*,\s*[\'"]id[\'"]\s*\)/', $code);

    $lookback = function (int $i, int $n) use ($sig, $fnAt): string {
        $s = $fnAt[$i] ?? '';
        for ($j = max(0, $i - $n); $j < $i; $j++) $s .= ' ' . $sig[$j][1];
        return $s;
    };

    $varCount = []; $varLine = []; $echoLines = []; $superLines = [];

    // 5. Правила
    foreach ($sig as $i => [$id, $text, $ln]) {
        $prev = $sig[$i - 1][1] ?? '';
        $next = $sig[$i + 1][1] ?? '';

        if ($id === T_VARIABLE) {
            $varCount[$text] = ($varCount[$text] ?? 0) + 1;
            $varLine[$text] ??= $ln;
            if (in_array($text, ['$_GET', '$_POST', '$_REQUEST', '$_COOKIE'], true)) $superLines[$ln] = true;

            // $rows[$id] — доступ по индексу массива, а не по полю id
            if ($next === '[' && ($sig[$i + 2][0] ?? 0) === T_VARIABLE
                && preg_match('/^\$(id|\w+Id)$/', $sig[$i + 2][1])
                && ($sig[$i + 3][1] ?? '') === ']'
                && ($sig[$i + 4][1] ?? '') !== '='
                && !$keyedById && !in_array($text, SUPERGLOBALS, true)
                && preg_match('/[\'"]id[\'"]/', $code)) {
                $add($ln, 'error', "{$text}[{$sig[$i + 2][1]}] ищет по индексу массива, а не по полю id: индексы идут с 0 и сдвигаются после удаления");
            }
        }
        if ($id === T_ECHO || $id === T_PRINT || $id === T_OPEN_TAG_WITH_ECHO) $echoLines[$ln] = true;

        if ($id === T_IS_EQUAL || $id === T_IS_NOT_EQUAL) {
            $add($ln, 'warn', "Нестрогое сравнение «{$text}», лучше " . ($id === T_IS_EQUAL ? '===' : '!=='));
        }
        if ($text === '@' && $id === null) $add($ln, 'warn', 'Оператор @ скрывает ошибки');
        if ($id === T_GLOBAL) $add($ln, 'warn', 'Использование global усложняет поддержку кода');
        if ($id === T_EVAL) $add($ln, 'warn', 'eval() опасен: возможно выполнение чужого кода');
        if ($id === T_EXIT && $next === '(' && ($sig[$i + 2][0] ?? 0) === T_CONSTANT_ENCAPSED_STRING) {
            $add($ln, 'warn', 'die/exit со строкой выводит сообщение в обход обработки ошибок');
        }
        if ($id === T_OPEN_TAG && $text === '<?') {
            $add($ln, 'warn', 'Короткий открывающий тег <? может не работать на сервере');
        }

        // Проверка уникальности: id должен сравниваться через !==
        if ($id === T_IS_IDENTICAL && preg_match('/unique|dupl|exist|conflict/i', $fnAt[$i])
            && in_array($sig[$i - 2][1] ?? '', ["'id'", '"id"'], true)
            && ($sig[$i + 1][0] ?? 0) === T_VARIABLE) {
            $add($ln, 'error', 'В проверке уникальности id сравнивается через ===, нужно !== (исключить саму запись). Сейчас дубликаты проходят');
        }

        // Границы диапазона
        if ($id === T_IS_GREATER_OR_EQUAL && ($sig[$i + 1][0] ?? 0) === T_LNUMBER) {
            for ($j = max(0, $i - 8); $j < $i; $j++) {
                if ($sig[$j][1] === '<' && ($sig[$j + 1][0] ?? 0) === T_LNUMBER) {
                    $add($ln, 'warn', "Граница «>= {$sig[$i + 1][1]}» исключает {$sig[$i + 1][1]} — проверьте, нужно ли включительно");
                    break;
                }
            }
        }

        // catch, который молча глотает исключение
        if ($id === T_CATCH && $next === '(') {
            $close = matchClose($sig, $i + 1);
            $open = $close + 1;
            if (($sig[$open][1] ?? '') === '{') {
                $end = matchClose($sig, $open);
                $handled = false;
                for ($j = $open + 1; $j < $end; $j++) {
                    [$bid, $bt] = $sig[$j];
                    if (in_array($bid, [T_THROW, T_RETURN, T_EXIT], true)
                        || ($bid === T_STRING && preg_match('/^(fail|reply|abort|trigger_error)$|log/i', $bt))) {
                        $handled = true; break;
                    }
                }
                if (!$handled) {
                    $type = $sig[$i + 2][1] ?? '';
                    $add($ln, 'warn', "catch ({$type}) глотает исключение: нет ни логирования, ни ошибки клиенту, выполнение идёт дальше с подменённым значением");
                }
            }
        }

        // 'Location' вместе с кодом 200
        if ($id === T_CONSTANT_ENCAPSED_STRING && stripos($text, 'location') !== false) {
            $a = stmtStart($sig, $i); $b = stmtEnd($sig, $i);
            for ($j = $a; $j <= $b; $j++) {
                if ($sig[$j][0] === T_LNUMBER && $sig[$j][1] === '200') {
                    $add($ln, 'warn', 'Заголовок Location с кодом 200: для созданного ресурса нужен 201 (или 3xx для редиректа)');
                    break;
                }
            }
        }

        // Вызовы функций
        if ($id === T_STRING && $next === '(' && !in_array($prev, ['->', '::', '?->', 'function', 'new'], true)) {
            $fn = strtolower($text);
            $close = matchClose($sig, $i + 1);

            if (in_array($fn, DEPRECATED, true) || str_starts_with($fn, 'mysql_')) {
                $add($ln, 'warn', "Функция {$text}() устарела или удалена в PHP 7+");
            } elseif (in_array($fn, DANGEROUS, true)) {
                $add($ln, 'warn', "Функция {$text}() потенциально опасна");
            } elseif (in_array($fn, DEBUG, true)) {
                $add($ln, 'warn', "Отладочный вызов {$text}() — уберите перед релизом");
            }

            if ($fn === 'array_filter') {
                $hasEq = $hasNe = false;
                for ($j = $i + 2; $j < $close; $j++) {
                    if (in_array($sig[$j][0], [T_IS_IDENTICAL, T_IS_EQUAL], true)) $hasEq = true;
                    if (in_array($sig[$j][0], [T_IS_NOT_IDENTICAL, T_IS_NOT_EQUAL], true)) $hasNe = true;
                }
                if ($hasEq && !$hasNe && preg_match('/delete|remove|unset/i', $lookback($i, 40))) {
                    $add($ln, 'error', 'Удаление через array_filter с «===»: фильтр оставляет только совпадающую запись и удаляет все остальные. Нужно !==');
                }
                if ($prev === '=') {
                    $add($ln, 'warn', 'array_filter сохраняет ключи: после него нужен array_values(), иначе json_encode может выдать объект вместо массива');
                }
            }

            if ($fn === 'array_merge' && ($sig[$i + 2][1] ?? '') === '[') {
                $cl = matchClose($sig, $i + 2);
                $defaults = false;
                for ($j = $i + 3; $j < $cl; $j++) {
                    if ($sig[$j][0] === T_DOUBLE_ARROW) {
                        $v = strtolower($sig[$j + 1][1] ?? '');
                        if (in_array($v, ["''", '""', '0', 'null', 'false'], true)) { $defaults = true; break; }
                    }
                }
                if ($defaults) {
                    $level = preg_match('/patch|put|update/i', $lookback($i, 80)) ? 'error' : 'warn';
                    $add($ln, $level, 'array_merge с литералом-«пустышкой» вместо существующей записи: при частичном обновлении затирает остальные поля. Нужно array_merge($rows[$key], $data)');
                }
            }

            if ($fn === 'count' && ($sig[$close + 1][1] ?? '') === '+' && ($sig[$close + 2][1] ?? '') === '1'
                && preg_match('/\bid\b|[a-z]Id\b/', $lookback($i, 6))) {
                $add($ln, 'warn', 'id = count() + 1 даёт дубликаты после удаления записей. Берите max(id) + 1');
            }

            if ($fn === 'error_log') {
                $inner = '';
                for ($j = $i + 2; $j < $close; $j++) $inner .= $sig[$j][1] . ' ';
                if (stripos($inner, 'get_class') !== false && stripos($inner, 'getMessage') === false) {
                    $add($ln, 'warn', 'В лог пишется только имя класса исключения: добавьте getMessage(), getFile() и getLine()');
                }
            }

            if ($fn === 'parse_url' && $prev === '=') {
                $a = $i; $b = stmtEnd($sig, $i); $safe = false;
                for ($j = $a; $j <= $b; $j++) {
                    if ($sig[$j][0] === T_COALESCE || $sig[$j][0] === T_STRING_CAST) $safe = true;
                }
                if (!$safe) $add($ln, 'warn', 'parse_url() может вернуть null/false; передача в preg_match() даст deprecated в PHP 8.1+. Добавьте ?? \'\'');
            }

            if ($fn === 'is_numeric' && $hasIntCast) {
                $add($ln, 'warn', 'is_numeric() пропускает 2.7, "1e1" и " 3", а (int) потом молча обрезает значение. Используйте is_int() или filter_var()');
            }

            if ($fn === 'file_put_contents' && !$hasFlock && $hasGet) {
                for ($j = $i + 2; $j < $close; $j++) {
                    if ($sig[$j][0] === T_STRING && $sig[$j][1] === 'LOCK_EX') {
                        $add($ln, 'warn', 'LOCK_EX защищает только запись: цикл «прочитать → изменить → записать» не атомарен, параллельные запросы потеряют данные. Нужен flock() на всю операцию');
                        break;
                    }
                }
            }

            if (str_starts_with($fn, 'preg_') && ($sig[$i + 2][0] ?? 0) === T_CONSTANT_ENCAPSED_STRING) {
                $s = substr($sig[$i + 2][1], 1, -1);
                $d = $s[0] ?? '';
                $p = $d !== '' ? strrpos($s, $d) : false;
                if ($p !== false && $p > 0) {
                    $pat = substr($s, 1, $p - 1);
                    $mods = substr($s, $p + 1);
                    if (str_ends_with($pat, '$') && !str_contains($mods, 'D') && !str_contains($mods, 'm')) {
                        $add($ln, 'warn', 'В регулярке «$» допускает завершающий перевод строки. Добавьте модификатор D (если строка не обрезана trim())');
                    }
                }
            }
        }
    }

    // XSS: echo + $_GET/$_POST на одной строке
    foreach ($echoLines as $ln => $_) {
        if (isset($superLines[$ln])) {
            $add($ln, 'warn', 'Вывод пользовательских данных без htmlspecialchars() — риск XSS');
        }
    }
    // Переменные, которые встречаются только один раз
    foreach ($varCount as $name => $cnt) {
        if ($cnt === 1 && !in_array($name, SUPERGLOBALS, true)) {
            $add($varLine[$name], 'warn', "Переменная {$name} нигде не используется");
        }
    }

    // Дополнительные локальные проверки по токенам.
    runExtraTokenChecks($sig, $add);

    // Настоящий PHP-линтер и необязательный PHPStan.
    foreach (runExternalAnalyzers($code) as $externalIssue) {
        $add((int)$externalIssue['line'], $externalIssue['level'], $externalIssue['msg']);
    }

    return $issues;
}

$code = $_POST['code'] ?? '';
$issues = $code !== '' ? analyze($code) : [];
ksort($issues);
$lines = $code !== '' ? preg_split('/\R/', $code) : [];
$e = fn(string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

$cnt = ['error' => 0, 'warn' => 0, 'ok' => 0];
foreach ($lines as $n => $l) {
    $lvl = $issues[$n + 1]['level'] ?? (trim($l) === '' ? null : 'ok');
    if ($lvl) $cnt[$lvl]++;
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>PHP-анализатор кода</title>
<style>
:root { --bg:#f6f7f9; --fg:#1b1f24; --card:#fff; --bd:#d8dce2;
  --red:#fde2e2; --red-b:#d62828; --yel:#fff4cc; --yel-b:#e0a800; --blu:#e3f0ff; --blu-b:#1f6feb; }
@media (prefers-color-scheme: dark) { :root { --bg:#14171c; --fg:#e6e8eb; --card:#1d2128; --bd:#323842;
  --red:#4a1f22; --yel:#4a3d12; --blu:#16304f; } }
* { box-sizing:border-box; }
body { margin:0; padding:24px; background:var(--bg); color:var(--fg); font:15px/1.5 system-ui, sans-serif; }
main { max-width:1100px; margin:0 auto; }
h1 { font-size:22px; margin:0 0 16px; }
h2 { font-size:16px; margin:20px 0 8px; }
textarea { width:100%; height:240px; padding:12px; background:var(--card); color:var(--fg);
  border:1px solid var(--bd); border-radius:8px; font:14px/1.5 ui-monospace, Consolas, monospace; resize:vertical; }
button { margin:12px 0; padding:10px 22px; border:0; border-radius:8px; background:var(--blu-b); color:#fff; font-size:15px; cursor:pointer; }
.legend { display:flex; gap:16px; flex-wrap:wrap; margin:8px 0 16px; font-size:14px; }
.dot { display:inline-block; width:12px; height:12px; border-radius:3px; margin-right:6px; vertical-align:-1px; }
.list { list-style:none; margin:0 0 16px; padding:0; display:grid; gap:6px; }
.list li { padding:8px 12px; border-left:4px solid transparent; border-radius:4px; font-size:14px; }
.list b { margin-right:8px; }
.result { background:var(--card); border:1px solid var(--bd); border-radius:8px; overflow-x:auto; }
.row { display:flex; border-left:4px solid transparent; font:14px/1.6 ui-monospace, Consolas, monospace; }
.row .n { flex:0 0 48px; text-align:right; padding:0 10px; opacity:.55; user-select:none; }
.row .c { flex:1; padding:0 10px; white-space:pre; min-width:0; }
.error { background:var(--red); border-color:var(--red-b); }
.warn  { background:var(--yel); border-color:var(--yel-b); }
.ok    { background:var(--blu); border-color:var(--blu-b); }
</style>
</head>
<body>
<main>
  <h1>PHP-анализатор кода</h1>
  <form method="post">
    <textarea name="code" placeholder="Вставьте PHP-код сюда..." spellcheck="false"><?= $e($code) ?></textarea>
    <button type="submit">Проверить</button>
  </form>

  <div class="legend">
    <span><i class="dot" style="background:var(--red-b)"></i>Ошибка: <?= $cnt['error'] ?></span>
    <span><i class="dot" style="background:var(--yel-b)"></i>Предупреждение: <?= $cnt['warn'] ?></span>
    <span><i class="dot" style="background:var(--blu-b)"></i>Без проблем: <?= $cnt['ok'] ?></span>
  </div>

<?php if ($issues): ?>
  <h2>Найденные проблемы</h2>
  <ul class="list">
<?php foreach ($issues as $num => $info): foreach ($info['msgs'] as [$lv, $m]): ?>
    <li class="<?= $lv ?>"><b>Строка <?= $num ?></b><?= $e($m) ?></li>
<?php endforeach; endforeach; ?>
  </ul>
<?php endif; ?>

<?php if ($lines): ?>
  <h2>Код</h2>
  <div class="result">
<?php foreach ($lines as $n => $l):
    $num = $n + 1;
    $class = $issues[$num]['level'] ?? (trim($l) === '' ? '' : 'ok');
?>
    <div class="row <?= $class ?>"><span class="n"><?= $num ?></span><span class="c"><?= $e($l) ?></span></div>
<?php endforeach; ?>
  </div>
<?php endif; ?>
</main>
</body>
</html>