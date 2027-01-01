<?php
/*
 * The part of the Jinja templates of Home Assistant that devices use in their MQTT Discovery descriptions:
 * {{ value_json.temperature | round(1) }}, {% if value == 'ON' %}1{% else %}0{% endif %}. Nothing is executed as PHP.
 */

class messagesMqttdTemplate
{
    private $tokens;
    private $at;
    private $vars;

    // The text, null - the template can not be read or the value is not there
    public static function render($template, $vars)
    {
        static $parts = array();
        $key = md5($template);
        if (!isset($parts[$key])) {
            if (count($parts) > 3000) {
                $parts = array();
            }
            $parts[$key] = preg_split('/(\{\{.*?\}\}|\{%.*?%\}|\{#.*?#\})/s', (string)$template, -1, PREG_SPLIT_DELIM_CAPTURE);
        }
        $self = new self();
        $self->vars = $vars;
        try {
            return trim($self->blocks($parts[$key]));
        } catch (Exception $e) {
            return null;
        }
    }

    private function blocks($parts)
    {
        $out = '';
        $stack = array(); // of "if": [shown now, a branch has been taken, the outer one is shown]
        $shown = true;
        foreach ($parts as $part) {
            $mark = substr($part, 0, 2);
            if ($mark == '{#') {
                continue;
            }
            if ($mark == '{{') {
                if ($shown) {
                    $out .= self::text($this->calc(trim(preg_replace('/^-(?=\s)|(?<=\s)-$/', '', substr($part, 2, -2)))));
                }
                continue;
            }
            if ($mark != '{%') {
                if ($shown) {
                    $out .= count($parts) > 1 && trim($part) === '' ? '' : $part;
                }
                continue;
            }
            $code = trim(preg_replace('/^-(?=\s)|(?<=\s)-$/', '', substr($part, 2, -2)));
            if (preg_match('/^if\s(.+)$/s', $code, $m)) {
                $yes = $shown && self::truth($this->calc($m[1]));
                $stack[] = array($yes, $shown);
                $shown = $yes;
            } elseif (preg_match('/^elif\s(.+)$/s', $code, $m) && $stack) {
                list($taken, $outer) = array_pop($stack);
                $shown = $outer && !$taken && self::truth($this->calc($m[1]));
                $stack[] = array($taken || $shown, $outer);
            } elseif ($code == 'else' && $stack) {
                list($taken, $outer) = array_pop($stack);
                $shown = $outer && !$taken;
                $stack[] = array(true, $outer);
            } elseif ($code == 'endif' && $stack) {
                $last = array_pop($stack);
                $shown = $last[1];
            } elseif (preg_match('/^set\s+([a-z_]\w*)\s*=(?!=)(.+)$/is', $code, $m)) {
                if ($shown) {
                    $this->vars[$m[1]] = $this->calc($m[2]);
                }
            } else {
                throw new Exception('block');
            }
        }
        return $out;
    }

    public static function text($v)
    {
        if (is_bool($v)) {
            return $v ? 'True' : 'False';
        }
        if ($v === null) {
            throw new Exception('undefined');
        }
        if (is_float($v)) {
            return floor($v) == $v && abs($v) < 1e15 ? number_format($v, 1, '.', '') : str_replace(',', '.', (string)round($v, 10));
        }
        return is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : (string)$v;
    }

    private static function truth($v)
    {
        return is_string($v) ? $v !== '' : !empty($v);
    }

    private static function number($v)
    {
        if (is_bool($v)) {
            return (int)$v;
        }
        if (is_string($v) && is_numeric(trim($v))) {
            $v = trim($v) + 0;
        }
        return is_int($v) || is_float($v) ? $v : null;
    }

    private function calc($code)
    {
        if (strlen($code) > 5000 || !preg_match_all('~\s*(?:(\d+\.\d+|\d+)|("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\')|([a-z_]\w*)|(==|!=|<=|>=|//|[-+*/%<>()\[\]{},:.|\~]))~Ai', $code, $m, PREG_SET_ORDER)
            || trim(substr($code, array_sum(array_map(function ($x) { return strlen($x[0]); }, $m)))) != '') {
            throw new Exception('code');
        }
        $keep = array($this->tokens, $this->at);
        $this->tokens = array();
        foreach ($m as $x) {
            if (isset($x[4])) {
                $this->tokens[] = array('op', $x[4]);
            } elseif (isset($x[3]) && $x[3] !== '') {
                $this->tokens[] = array('name', $x[3]);
            } elseif (isset($x[2]) && $x[2] !== '') {
                $this->tokens[] = array('value', stripcslashes(substr($x[2], 1, -1)));
            } else {
                $this->tokens[] = array('value', $x[1] + 0);
            }
        }
        $this->at = 0;
        $value = $this->choice();
        if ($this->at < count($this->tokens)) {
            throw new Exception('rest');
        }
        list($this->tokens, $this->at) = $keep;
        return $value;
    }

    private function is($text, $type = 'op')
    {
        if (isset($this->tokens[$this->at]) && $this->tokens[$this->at][0] == $type && $this->tokens[$this->at][1] === $text) {
            $this->at++;
            return true;
        }
        return false;
    }

    private function need($text)
    {
        if (!$this->is($text)) {
            throw new Exception($text);
        }
    }

    private function word()
    {
        if (!isset($this->tokens[$this->at]) || $this->tokens[$this->at][0] != 'name') {
            throw new Exception('name');
        }
        return $this->tokens[$this->at++][1];
    }

    private function choice()
    {
        $value = $this->either();
        while ($this->is('if', 'name')) {
            $yes = $this->either();
            $other = $this->is('else', 'name') ? $this->choice() : '';
            $value = self::truth($yes) ? $value : $other;
        }
        return $value;
    }

    private function either()
    {
        $value = $this->both();
        while ($this->is('or', 'name')) {
            $next = $this->both();
            $value = self::truth($value) ? $value : $next;
        }
        return $value;
    }

    private function both()
    {
        $value = $this->negation();
        while ($this->is('and', 'name')) {
            $next = $this->negation();
            $value = self::truth($value) ? $next : $value;
        }
        return $value;
    }

    private function negation()
    {
        return $this->is('not', 'name') ? !self::truth($this->negation()) : $this->comparison();
    }

    private static function same($a, $b)
    {
        return is_string($a) || is_string($b) || $a === null || $b === null ? $a === $b : $a == $b;
    }

    private function comparison()
    {
        $value = $this->sum();
        while (true) {
            if ($this->is('==')) {
                $value = self::same($value, $this->sum());
            } elseif ($this->is('!=')) {
                $value = !self::same($value, $this->sum());
            } elseif ($this->is('<=')) {
                $value = $value <= $this->sum();
            } elseif ($this->is('>=')) {
                $value = $value >= $this->sum();
            } elseif ($this->is('<')) {
                $value = $value < $this->sum();
            } elseif ($this->is('>')) {
                $value = $value > $this->sum();
            } elseif ($this->is('is', 'name')) {
                $not = $this->is('not', 'name');
                $value = $this->test($value, $this->word()) != $not;
            } elseif (($in = $this->is('in', 'name')) || $this->is('not', 'name')) {
                if (!$in && !$this->is('in', 'name')) {
                    throw new Exception('in');
                }
                $list = $this->sum();
                $has = is_array($list) ? (array_keys($list) === range(0, count($list) - 1) ? in_array($value, $list) : isset($list[$value])) : (string)$value !== '' && strpos((string)$list, (string)$value) !== false;
                $value = $has == $in;
            } else {
                return $value;
            }
        }
    }

    private function test($value, $name)
    {
        $tests = array('defined' => $value !== null, 'undefined' => $value === null, 'none' => $value === null, 'number' => is_int($value) || is_float($value),
            'string' => is_string($value), 'mapping' => is_array($value), 'true' => $value === true, 'false' => $value === false);
        if (!isset($tests[$name])) {
            throw new Exception('test');
        }
        return $tests[$name];
    }

    private function sum()
    {
        $value = $this->product();
        while (true) {
            if ($this->is('~')) {
                $value = self::text($value) . self::text($this->product());
                continue;
            }
            $plus = $this->is('+');
            if (!$plus && !$this->is('-')) {
                return $value;
            }
            $next = $this->product();
            if ($plus && is_string($value) && is_string($next)) {
                $value .= $next;
                continue;
            }
            $value = $this->count($value, $next, $plus ? '+' : '-');
        }
    }

    private function count($a, $b, $op)
    {
        if (is_string($a) || is_string($b) || ($a = self::number($a)) === null || ($b = self::number($b)) === null || (in_array($op, array('/', '//', '%'), true) && $b == 0)) {
            throw new Exception('number');
        }
        switch ($op) {
            case '+': return $a + $b;
            case '-': return $a - $b;
            case '*': return $a * $b;
            case '/': return (float)($a / $b);
            case '//': return is_int($a) && is_int($b) ? (int)floor($a / $b) : floor($a / $b);
        }
        return is_int($a) && is_int($b) ? $a - $b * (int)floor($a / $b) : $a - $b * floor($a / $b);
    }

    private function product()
    {
        $value = $this->sign();
        while (true) {
            $found = '';
            foreach (array('*', '//', '/', '%') as $op) {
                if ($this->is($op)) {
                    $found = $op;
                    break;
                }
            }
            if ($found == '') {
                return $value;
            }
            $value = $this->count($value, $this->sign(), $found);
        }
    }

    private function sign()
    {
        return $this->is('-') ? $this->count(0, $this->sign(), '-') : $this->filtered();
    }

    private function filtered()
    {
        $value = $this->path();
        while ($this->is('|')) {
            $name = $this->word();
            $value = $this->filter($name, $value, $this->is('(') ? $this->arguments() : array());
        }
        return $value;
    }

    private function arguments()
    {
        $list = array();
        while (!$this->is(')')) {
            // name=value: only the order matters here
            $list[] = $this->choice();
            if (!$this->is(',')) {
                $this->need(')');
                break;
            }
        }
        return $list;
    }

    private function filter($name, $v, $a)
    {
        $number = self::number($v);
        switch ($name) {
            case 'is_defined':
                if ($v === null) {
                    throw new Exception('undefined');
                }
                return $v;
            case 'default': case 'd': return $v === null || (!empty($a[1]) && !self::truth($v)) ? (isset($a[0]) ? $a[0] : '') : $v;
            case 'float': return $number === null ? (array_key_exists(0, $a) ? $a[0] : 0.0) : (float)$number;
            case 'int': return $number === null ? (array_key_exists(0, $a) ? $a[0] : 0) : (int)$number;
            case 'bool': return in_array(strtolower(self::text($v)), array('1', 'true', 'yes', 'on', 'enable'), true);
            case 'iif': return self::truth($v) ? (isset($a[0]) ? $a[0] : true) : (isset($a[1]) ? $a[1] : false);
            case 'string': return self::text($v);
            case 'lower': return mb_strtolower(self::text($v), 'UTF-8');
            case 'upper': return mb_strtoupper(self::text($v), 'UTF-8');
            case 'trim': return trim(self::text($v));
            case 'title': return mb_convert_case(self::text($v), MB_CASE_TITLE, 'UTF-8');
            case 'capitalize': return mb_strtoupper(mb_substr(self::text($v), 0, 1, 'UTF-8'), 'UTF-8') . mb_strtolower(mb_substr(self::text($v), 1, null, 'UTF-8'), 'UTF-8');
            case 'replace': return count($a) > 1 ? str_replace(self::text($a[0]), self::text($a[1]), self::text($v)) : $v;
            case 'tojson': case 'to_json': return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            case 'from_json': return json_decode(self::text($v), true);
            case 'length': case 'count': return is_array($v) ? count($v) : mb_strlen(self::text($v), 'UTF-8');
            case 'first': return is_array($v) && $v ? reset($v) : null;
            case 'last': return is_array($v) && $v ? end($v) : null;
            case 'join': return is_array($v) ? implode(isset($a[0]) ? $a[0] : '', array_map('self::text', $v)) : self::text($v);
        }
        if ($number === null || is_string($v)) {
            throw new Exception('filter');
        }
        switch ($name) {
            case 'abs': return abs($number);
            case 'round':
                $by = pow(10, isset($a[0]) ? (int)$a[0] : 0);
                $how = isset($a[1]) ? $a[1] : '';
                return $how == 'floor' ? (float)(floor($number * $by) / $by) : ($how == 'ceil' ? (float)(ceil($number * $by) / $by) : (float)round($number, isset($a[0]) ? (int)$a[0] : 0));
            case 'multiply': return $number * (isset($a[0]) ? self::number($a[0]) : 1);
            case 'add': return $number + (isset($a[0]) ? self::number($a[0]) : 0);
        }
        throw new Exception('filter');
    }

    private function path()
    {
        if (!isset($this->tokens[$this->at])) {
            throw new Exception('end');
        }
        list($type, $name) = $this->tokens[$this->at++];
        if ($type == 'value') {
            $value = $name;
        } elseif ($type == 'op' && $name == '(') {
            $value = $this->choice();
            $this->need(')');
        } elseif ($type == 'op' && $name == '[') {
            $value = array();
            while (!$this->is(']')) {
                $value[] = $this->choice();
                if (!$this->is(',')) {
                    $this->need(']');
                    break;
                }
            }
        } elseif ($type == 'op' && $name == '{') {
            $value = array();
            while (!$this->is('}')) {
                $key = $this->choice();
                $this->need(':');
                $value[is_scalar($key) ? (string)$key : ''] = $this->choice();
                if (!$this->is(',')) {
                    $this->need('}');
                    break;
                }
            }
        } elseif ($type == 'name') {
            $words = array('true' => true, 'false' => false, 'none' => null);
            if (array_key_exists(strtolower($name), $words)) {
                $value = $words[strtolower($name)];
            } elseif (in_array($name, array('float', 'int', 'bool', 'iif'), true) && $this->is('(')) {
                $a = $this->arguments();
                $value = $this->filter($name, array_shift($a), $a);
            } else {
                $value = isset($this->vars[$name]) ? $this->vars[$name] : null;
                if (isset($this->tokens[$this->at]) && $this->tokens[$this->at] === array('op', '(')) {
                    throw new Exception('function');
                }
            }
        } else {
            throw new Exception('sign');
        }
        while (true) {
            if ($this->is('.')) {
                $key = isset($this->tokens[$this->at]) && is_int($this->tokens[$this->at][1]) ? $this->tokens[$this->at++][1] : $this->word();
                if ($this->is('(')) {
                    $value = $this->method($key, $value, $this->arguments());
                    continue;
                }
            } elseif ($this->is('[')) {
                $key = $this->choice();
                $this->need(']');
            } else {
                return $value;
            }
            if (is_string($value) && is_int($key)) {
                $value = (string)substr($value, $key, 1);
            } else {
                if (is_array($value) && is_int($key) && $key < 0) {
                    $key += count($value);
                }
                $value = is_array($value) && is_scalar($key) && isset($value[$key]) ? $value[$key] : null;
            }
        }
    }

    private function method($name, $v, $a)
    {
        if ($name == 'get' && isset($a[0])) {
            return is_array($v) && is_scalar($a[0]) && isset($v[$a[0]]) ? $v[$a[0]] : (isset($a[1]) ? $a[1] : null);
        }
        $words = array('lower' => 'lower', 'upper' => 'upper', 'strip' => 'trim', 'replace' => 'replace', 'title' => 'title', 'capitalize' => 'capitalize');
        if (isset($words[$name])) {
            return $this->filter($words[$name], $v, $a);
        }
        if ($name == 'split') {
            return isset($a[0]) && $a[0] !== '' ? explode(self::text($a[0]), self::text($v)) : preg_split('/\s+/', trim(self::text($v)));
        }
        if ($name == 'startswith' && isset($a[0])) {
            return strpos(self::text($v), self::text($a[0])) === 0;
        }
        throw new Exception('method');
    }
}
