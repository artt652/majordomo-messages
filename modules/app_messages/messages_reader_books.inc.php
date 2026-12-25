<?php
/*
 * Books of the "Reader" chat: a file or a text becomes chapters, paragraphs and fragments for the speech.
 * TXT, FB2, EPUB, DOCX, HTML, also in a ZIP. The kind is recognized by the content, not by the name.
 */

define('MESSAGES_READER_FILE_MAX', 41943040); // 40 MB
define('MESSAGES_READER_TEXT_MAX', 20000000); // bytes of the text
define('MESSAGES_READER_CHAPTER_MAX', 40000); // characters, longer chapters are cut into parts

// array('title', 'author', 'lang', 'chars', 'chapters' => array(array('title', 'chars', 'count', 'body' => array(array(kind, array(fragments)))))) or array('error')
// kind: h - a heading, p - a paragraph
function messagesReaderParse($data, $name)
{
    $book = messagesReaderBlocks($data, $name, 0);
    if (!empty($book['error'])) {
        return $book;
    }
    $chapters = messagesReaderChapters($book['blocks']);
    if (!$chapters) {
        return array('error' => 'empty');
    }
    $chars = 0;
    $sample = '';
    foreach ($chapters as $chapter) {
        $chars += $chapter['chars'];
        foreach ($chapter['body'] as $paragraph) {
            if (strlen($sample) < 20000) {
                $sample .= ' ' . implode(' ', $paragraph[1]);
            }
        }
    }
    $title = messagesReaderLine(isset($book['title']) ? $book['title'] : '');
    if ($title == '') {
        $title = messagesReaderLine(preg_replace('/(\.(txt|fb2|epub|docx|html?|md|zip))+$/i', '', $name));
    }
    return array('title' => mb_substr($title, 0, 200, 'UTF-8'), 'author' => mb_substr(messagesReaderLine(isset($book['author']) ? $book['author'] : ''), 0, 200, 'UTF-8'),
        'lang' => messagesReaderLang($sample, isset($book['lang']) ? $book['lang'] : ''), 'chars' => $chars, 'chapters' => $chapters);
}

// The language of the text: by the letters, then as the book says
function messagesReaderLang($text, $said)
{
    $said = preg_match('/^[a-z]{2}/i', trim((string)$said), $m) ? strtolower($m[0]) : '';
    $cyr = preg_match_all('/\p{Cyrillic}/u', $text);
    $lat = preg_match_all('/\p{Latin}/u', $text);
    if ($cyr > $lat) {
        return in_array($said, array('uk', 'be', 'bg', 'sr', 'mk', 'kk', 'ky', 'mn', 'tg'), true) ? $said : (preg_match('/[\x{0456}\x{0457}\x{0454}\x{0491}]/u', $text) ? 'uk' : 'ru');
    }
    return $said != '' && !in_array($said, array('ru', 'uk', 'be', 'bg'), true) ? $said : ($lat ? 'en' : $said);
}

function messagesReaderBlocks($data, $name, $depth)
{
    if (strlen($data) > MESSAGES_READER_FILE_MAX) {
        return array('error' => 'huge');
    }
    if (substr($data, 0, 4) == "PK\x03\x04") {
        return messagesReaderZip($data, $depth);
    }
    if (preg_match('/^(%PDF|\{\\\\rtf|\xD0\xCF\x11\xE0|Rar!|7z\xBC\xAF|AT&TFORM)/', $data) || substr($data, 60, 8) == 'BOOKMOBI') {
        return array('error' => 'format');
    }
    $head = substr($data, 0, 4096);
    if (strpos(str_replace("\0", '', $head), '<FictionBook') !== false) {
        return messagesReaderFb2($data);
    }
    $utf16 = in_array(substr($data, 0, 2), array("\xFF\xFE", "\xFE\xFF"), true);
    if (!$utf16 && strpos($head, "\0") !== false) {
        return array('error' => 'format');
    }
    $text = messagesReaderUtf8($data);
    if (preg_match('/^\s*(<\?xml[^>]*>\s*)?(<!--.*?-->\s*)?<(!doctype html|html|body)\b/is', substr($text, 0, 4096))) {
        $book = array('blocks' => messagesReaderHtml($text));
        if (preg_match('#<title[^>]*>(.*?)</title>#is', substr($text, 0, 20000), $m)) {
            $book['title'] = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
        }
        return $book;
    }
    return array('blocks' => messagesReaderTxt($text));
}

// Text in UTF-8. Old Cyrillic encodings are told apart by the frequent letters: lower case is much more frequent than upper
function messagesReaderUtf8($data)
{
    if (substr($data, 0, 3) == "\xEF\xBB\xBF") {
        return mb_convert_encoding(substr($data, 3), 'UTF-8', 'UTF-8');
    }
    if (substr($data, 0, 2) == "\xFF\xFE") {
        return mb_convert_encoding(substr($data, 2), 'UTF-8', 'UTF-16LE');
    }
    if (substr($data, 0, 2) == "\xFE\xFF") {
        return mb_convert_encoding(substr($data, 2), 'UTF-8', 'UTF-16BE');
    }
    if (mb_check_encoding($data, 'UTF-8')) {
        return $data;
    }
    $sample = substr($data, 0, 60000);
    $best = '';
    $top = -1;
    foreach (array('Windows-1251', 'KOI8-R', 'CP866') as $charset) {
        $text = @mb_convert_encoding($sample, 'UTF-8', $charset);
        // o, e, a, i, n, t in lower case
        $score = 3 * preg_match_all('/[\x{043E}\x{0435}\x{0430}\x{0438}\x{043D}\x{0442}]/u', $text) + preg_match_all('/[\x{0430}-\x{044F}]/u', $text)
            - 3 * preg_match_all('/[\x{0430}-\x{044F}][\x{0410}-\x{042F}]|[^\p{L}\p{N}\p{P}\p{Z}\s]/u', $text);
        if ($score > $top) {
            $top = $score;
            $best = $charset;
        }
    }
    // several broken bytes in a UTF-8 file are not another encoding
    $utf = mb_convert_encoding($data, 'UTF-8', 'UTF-8');
    if ($best == '' || preg_match_all('/\p{Cyrillic}/u', mb_strcut($utf, 0, 60000, 'UTF-8')) > strlen($sample) / 5) {
        return $utf;
    }
    return mb_convert_encoding($data, 'UTF-8', $best);
}

function messagesReaderLine($text)
{
    // the tables of MajorDoMo keep no characters longer than 3 bytes
    $text = preg_replace(array('/[\x{10000}-\x{10FFFF}\x{00AD}\x{200B}-\x{200F}\x{FEFF}]/u', '/[\s\x{00A0}\x00-\x1F]+/u'), array('', ' '), (string)$text);
    return trim((string)$text);
}

// Plain text: paragraphs by lines, or by empty lines when the lines are cut to a width
function messagesReaderTxt($text)
{
    $text = str_replace(array("\r\n", "\r", "\f"), "\n", $text);
    $lines = explode("\n", substr($text, 0, MESSAGES_READER_TEXT_MAX));
    $full = $wide = $empty = $indent = 0;
    foreach (array_slice($lines, 0, 3000) as $line) {
        $len = mb_strlen(rtrim($line), 'UTF-8');
        if (!$len) {
            $empty++;
            continue;
        }
        $full++;
        $wide += $len > 90 ? 1 : 0;
        $indent += preg_match('/^(\t| {2,})\S/', $line);
    }
    $cut = $full > 5 && $wide < $full * 0.05 && ($empty > $full * 0.02 || $indent > $full * 0.02);
    $words = 'chapter|part|book|prologue|epilogue|preface|introduction';
    if (defined('LANG_MESSAGES_READER_CHAPTER_WORDS')) {
        $words .= '|' . LANG_MESSAGES_READER_CHAPTER_WORDS;
    }
    $heading = '/^(#{1,3}\s+\S.*|(' . $words . ')(?![\p{L}]).{0,90}|[IVXLC]{1,7}\.?|\d{1,3}\.?)$/ui';
    $blocks = array();
    $now = '';
    $before = true; // an empty line before
    foreach ($lines as $line) {
        $clean = messagesReaderLine($line);
        if ($clean == '') {
            if ($now != '') {
                $blocks[] = array('p', $now);
            }
            $now = '';
            $before = true;
            continue;
        }
        if (($before || !$cut) && mb_strlen($clean, 'UTF-8') < 100 && preg_match($heading, $clean) && !preg_match('/[,;:]$/u', $clean)) {
            if ($now != '') {
                $blocks[] = array('p', $now);
            }
            $blocks[] = array('c', trim(ltrim($clean, '#')));
            $now = '';
        } elseif (!$cut) {
            $blocks[] = array('p', $clean);
        } elseif ($now != '' && preg_match('/^(\t| {2,})\S/', $line) && $indent < $full * 0.7) {
            $blocks[] = array('p', $now);
            $now = $clean;
        } else {
            // a word carried over to the next line
            $now = preg_match('/\p{L}-$/u', $now) && preg_match('/^\p{Ll}/u', $clean) ? substr($now, 0, -1) . $clean : trim($now . ' ' . $clean);
        }
        $before = false;
    }
    if ($now != '') {
        $blocks[] = array('p', $now);
    }
    return $blocks;
}

function messagesReaderDom($xml, $html = false)
{
    if (!class_exists('DOMDocument')) {
        return null;
    }
    // no external entities: the declaration is cut out, the network is off
    $xml = (string)preg_replace('/<!DOCTYPE[^>\[]*(\[.*?\])?\s*>/is', '', $xml, 1);
    if ($xml == '' || (!$html && stripos($xml, '<!ENTITY') !== false)) {
        return null;
    }
    $doc = new DOMDocument();
    $old = libxml_use_internal_errors(true);
    if ($html) {
        $ok = $doc->loadHTML('<?xml encoding="UTF-8">' . $xml, LIBXML_NONET);
    } else {
        $doc->recover = true;
        $ok = $doc->loadXML($xml, LIBXML_NONET | LIBXML_PARSEHUGE);
    }
    libxml_clear_errors();
    libxml_use_internal_errors($old);
    return $ok && $doc->documentElement ? $doc : null;
}

function messagesReaderChildren($node, $names)
{
    $list = array();
    if ($node) {
        foreach ($node->childNodes as $child) {
            if ($child->nodeType == XML_ELEMENT_NODE && in_array($child->localName, $names, true)) {
                $list[] = $child;
            }
        }
    }
    return $list;
}

function messagesReaderFb2($data)
{
    if (!class_exists('DOMDocument')) {
        return array('error' => 'dom');
    }
    // pictures
    $clean = '';
    $at = 0;
    while (($from = strpos($data, '<binary', $at)) !== false) {
        $clean .= substr($data, $at, $from - $at);
        $end = strpos($data, '</binary>', $from);
        $at = $end === false ? strlen($data) : $end + 9;
    }
    $clean .= substr($data, $at);
    unset($data);
    // the encoding of the declaration is not always the real one
    if (preg_match('/^[^>]*encoding=["\']utf-?8["\']/i', substr($clean, 0, 200)) && !mb_check_encoding($clean, 'UTF-8')) {
        $clean = messagesReaderUtf8($clean);
    }
    $doc = messagesReaderDom($clean);
    if (!$doc) {
        return array('error' => 'broken');
    }
    $book = array('blocks' => array());
    $text = function ($node, $name) {
        $found = messagesReaderChildren($node, array($name));
        return $found ? messagesReaderLine($found[0]->textContent) : '';
    };
    foreach (messagesReaderChildren($doc->documentElement, array('description')) as $description) {
        foreach (messagesReaderChildren($description, array('title-info')) as $info) {
            $book['title'] = $text($info, 'book-title');
            $book['lang'] = $text($info, 'lang');
            $authors = array();
            foreach (array_slice(messagesReaderChildren($info, array('author')), 0, 3) as $author) {
                $authors[] = messagesReaderLine($text($author, 'first-name') . ' ' . $text($author, 'last-name')) ?: $text($author, 'nickname');
            }
            $book['author'] = implode(', ', array_filter($authors));
        }
    }
    foreach (messagesReaderChildren($doc->documentElement, array('body')) as $i => $body) {
        // the other bodies are notes
        if ($i == 0 || $body->getAttribute('name') == '') {
            messagesReaderFb2Walk($body, $book['blocks']);
        }
    }
    return $book;
}

function messagesReaderFb2Walk($node, &$blocks)
{
    foreach ($node->childNodes as $child) {
        if ($child->nodeType != XML_ELEMENT_NODE) {
            continue;
        }
        $name = $child->localName;
        if ($name == 'title') {
            $lines = array();
            foreach (messagesReaderChildren($child, array('p')) as $p) {
                $lines[] = messagesReaderInline($p);
            }
            $title = messagesReaderJoin($lines);
            if ($title != '') {
                $blocks[] = array($node->localName == 'section' || $node->localName == 'body' ? 'c' : 'h', $title);
            }
        } elseif ($name == 'subtitle') {
            $blocks[] = array('h', messagesReaderInline($child));
        } elseif (in_array($name, array('p', 'v', 'text-author', 'td', 'th'), true)) {
            $blocks[] = array('p', messagesReaderInline($child));
        } elseif (!in_array($name, array('image', 'empty-line'), true)) {
            messagesReaderFb2Walk($child, $blocks);
        }
    }
}

// Lines of a title as one line
function messagesReaderJoin($lines)
{
    $text = '';
    foreach ($lines as $line) {
        $line = messagesReaderLine($line);
        if ($line != '') {
            $text .= $text == '' ? $line : (preg_match('/[\p{L}\p{N}]$/u', $text) ? '. ' : ' ') . $line;
        }
    }
    return $text;
}

// Text of an element without the marks of notes
function messagesReaderInline($node)
{
    $text = '';
    foreach ($node->childNodes as $child) {
        if ($child->nodeType == XML_TEXT_NODE || $child->nodeType == XML_CDATA_SECTION_NODE) {
            $text .= $child->nodeValue;
        } elseif ($child->nodeType == XML_ELEMENT_NODE) {
            $name = $child->localName;
            if ($name == 'a' && ($child->getAttribute('type') == 'note' || preg_match('/^\s*[\[{(]?(\d{1,4}|\*+)[\]})]?\s*$/', $child->textContent))) {
                continue;
            }
            if (in_array($name, array('script', 'style', 'svg', 'math'), true) || ($name == 'sup' && preg_match('/^\s*[\[(]?(\d{1,4}|\*+)[\])]?\s*$/', $child->textContent))) {
                continue;
            }
            $text .= $name == 'br' ? ' ' : messagesReaderInline($child);
        }
    }
    return $text;
}

function messagesReaderHtml($html)
{
    $doc = messagesReaderDom($html, true);
    $blocks = array();
    if ($doc) {
        $body = $doc->getElementsByTagName('body')->item(0);
        $line = '';
        messagesReaderHtmlWalk($body ? $body : $doc->documentElement, $blocks, $line);
        if (messagesReaderLine($line) != '') {
            $blocks[] = array('p', $line);
        }
    }
    return $blocks;
}

function messagesReaderHtmlWalk($node, &$blocks, &$line)
{
    static $block = array('p', 'div', 'section', 'article', 'main', 'header', 'footer', 'blockquote', 'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'table', 'tbody', 'thead', 'tr', 'td', 'th', 'pre', 'figure', 'figcaption', 'aside', 'center', 'hr', 'br', 'body');
    foreach ($node->childNodes as $child) {
        if ($child->nodeType == XML_TEXT_NODE || $child->nodeType == XML_CDATA_SECTION_NODE) {
            $line .= $child->nodeValue;
            continue;
        }
        if ($child->nodeType != XML_ELEMENT_NODE) {
            continue;
        }
        $name = strtolower($child->localName);
        if (in_array($name, array('script', 'style', 'svg', 'math', 'head', 'nav', 'template', 'button', 'select', 'form'), true)) {
            continue;
        }
        $heading = preg_match('/^h[1-6]$/', $name);
        if ($heading || in_array($name, $block, true)) {
            if (messagesReaderLine($line) != '') {
                $blocks[] = array('p', $line);
            }
            $line = '';
            if ($heading) {
                $blocks[] = array($name <= 'h3' ? 'c' : 'h', messagesReaderInline($child));
                continue;
            }
            messagesReaderHtmlWalk($child, $blocks, $line);
            if (messagesReaderLine($line) != '') {
                $blocks[] = array('p', $line);
            }
            $line = '';
            continue;
        }
        if ($name == 'a' || $name == 'sup') {
            $holder = $child->ownerDocument->createElement('span');
            $holder->appendChild($child->cloneNode(true));
            $line .= messagesReaderInline($holder);
            continue;
        }
        messagesReaderHtmlWalk($child, $blocks, $line);
    }
}

function messagesReaderZip($data, $depth)
{
    if (!class_exists('ZipArchive')) {
        return array('error' => 'zip');
    }
    $file = tempnam(sys_get_temp_dir(), 'msgbook');
    if (!$file || @file_put_contents($file, $data) === false) {
        return array('error' => 'disk');
    }
    unset($data);
    $zip = new ZipArchive();
    if ($zip->open($file) !== true) {
        @unlink($file);
        return array('error' => 'broken');
    }
    $left = 2 * MESSAGES_READER_FILE_MAX; // unpacked in total
    $read = function ($name) use ($zip, &$left) {
        $stat = $zip->statName($name);
        if (!$stat || $stat['size'] > MESSAGES_READER_FILE_MAX || $stat['size'] > $left) {
            return '';
        }
        $left -= $stat['size'];
        // the size in the archive may be a lie: never more than it says
        return (string)$zip->getFromName($name, $stat['size'] + 1);
    };
    if ($zip->locateName('META-INF/container.xml') !== false) {
        $book = messagesReaderEpub($read);
    } elseif ($zip->locateName('word/document.xml') !== false) {
        $book = messagesReaderDocx($read);
    } else {
        $book = array('error' => 'format');
        for ($i = 0; $depth == 0 && $i < min($zip->numFiles, 1000); $i++) {
            $name = (string)$zip->getNameIndex($i);
            if (preg_match('/\.(fb2|epub|docx|txt|html?)$/i', $name) && !preg_match('#(^|/)(\.|__MACOSX)#', $name)) {
                $inner = $read($name);
                $book = $inner != '' ? messagesReaderBlocks($inner, basename($name), 1) : array('error' => 'huge');
                if (empty($book['error']) && empty($book['title'])) {
                    $utf = mb_check_encoding($name, 'UTF-8') ? $name : mb_convert_encoding($name, 'UTF-8', 'CP866');
                    $book['title'] = preg_replace('/\.\w+$/', '', substr($utf, (int)strrpos('/' . $utf, '/')));
                }
                break;
            }
        }
    }
    $zip->close();
    @unlink($file);
    return $book;
}

function messagesReaderDocx($read)
{
    $doc = messagesReaderDom($read('word/document.xml'));
    if (!$doc) {
        return array('error' => class_exists('DOMDocument') ? 'broken' : 'dom');
    }
    $book = array('blocks' => array());
    foreach ($doc->getElementsByTagNameNS('*', 'p') as $p) {
        $text = '';
        $heading = 0;
        foreach ($p->getElementsByTagNameNS('*', '*') as $el) {
            if ($el->localName == 't') {
                $text .= $el->textContent;
            } elseif ($el->localName == 'tab' || $el->localName == 'br') {
                $text .= ' ';
            } elseif ($el->localName == 'pStyle') {
                foreach ($el->attributes as $attribute) {
                    // styles of Word: Heading1; in the Russian one - 1, 2, 3
                    if ($attribute->localName == 'val' && preg_match('/^(heading\s*)?([1-6])$|^(title)$/i', $attribute->value, $m)) {
                        $heading = !empty($m[2]) ? (int)$m[2] : 1;
                    }
                }
            }
        }
        $book['blocks'][] = array($heading ? ($heading < 4 ? 'c' : 'h') : 'p', $text);
    }
    $core = messagesReaderDom($read('docProps/core.xml') ?: '<x/>');
    if ($core) {
        foreach (array('title' => 'title', 'creator' => 'author') as $tag => $key) {
            $node = $core->getElementsByTagNameNS('*', $tag)->item(0);
            $book[$key] = $node ? $node->textContent : '';
        }
    }
    return $book;
}

function messagesReaderEpub($read)
{
    $container = messagesReaderDom($read('META-INF/container.xml'));
    $root = $container ? $container->getElementsByTagNameNS('*', 'rootfile')->item(0) : null;
    $opf_name = $root ? $root->getAttribute('full-path') : '';
    $opf = $opf_name != '' ? messagesReaderDom($read($opf_name)) : null;
    if (!$opf) {
        return array('error' => class_exists('DOMDocument') ? 'broken' : 'dom');
    }
    $path = function ($base, $href) {
        $href = rawurldecode(preg_replace('/#.*$/s', '', $href));
        $parts = array();
        foreach (explode('/', (strpos($base, '/') !== false ? dirname($base) . '/' : '') . $href) as $part) {
            if ($part == '..') {
                array_pop($parts);
            } elseif ($part != '' && $part != '.') {
                $parts[] = $part;
            }
        }
        return implode('/', $parts);
    };
    $book = array('blocks' => array());
    foreach (array('title' => 'title', 'creator' => 'author', 'language' => 'lang') as $tag => $key) {
        $node = $opf->getElementsByTagNameNS('http://purl.org/dc/elements/1.1/', $tag)->item(0);
        $book[$key] = $node ? $node->textContent : '';
    }
    $items = array();
    $toc = $nav = '';
    foreach ($opf->getElementsByTagNameNS('*', 'item') as $item) {
        $items[$item->getAttribute('id')] = $path($opf_name, $item->getAttribute('href'));
        if ($item->getAttribute('media-type') == 'application/x-dtbncx+xml') {
            $toc = $items[$item->getAttribute('id')];
        }
        if (preg_match('/\bnav\b/', $item->getAttribute('properties'))) {
            $nav = $items[$item->getAttribute('id')];
        }
    }
    // names of the chapters for files without headings
    $titles = array();
    $ncx = $toc != '' ? messagesReaderDom($read($toc)) : null;
    if ($ncx) {
        foreach ($ncx->getElementsByTagNameNS('*', 'navPoint') as $point) {
            $label = messagesReaderChildren($point, array('navLabel'));
            $content = messagesReaderChildren($point, array('content'));
            if ($label && $content) {
                $titles += array($path($toc, $content[0]->getAttribute('src')) => messagesReaderLine($label[0]->textContent));
            }
        }
    } elseif ($nav != '' && ($doc = messagesReaderDom($read($nav)))) {
        foreach ($doc->getElementsByTagNameNS('*', 'a') as $a) {
            $titles += array($path($nav, $a->getAttribute('href')) => messagesReaderLine($a->textContent));
        }
    }
    foreach ($opf->getElementsByTagNameNS('*', 'itemref') as $ref) {
        $id = $ref->getAttribute('idref');
        if (!isset($items[$id]) || $items[$id] == $nav || $ref->getAttribute('linear') == 'no') {
            continue;
        }
        $blocks = array();
        foreach (messagesReaderHtml(messagesReaderUtf8($read($items[$id]))) as $block) {
            if (messagesReaderLine($block[1]) != '') {
                $blocks[] = $block;
            }
        }
        if (!$blocks) {
            continue;
        }
        if ($blocks[0][0] != 'c' && !empty($titles[$items[$id]])) {
            // the name may be there as an ordinary line
            $same = mb_strtolower(messagesReaderLine($blocks[0][1]), 'UTF-8') == mb_strtolower($titles[$items[$id]], 'UTF-8');
            if ($same) {
                $blocks[0][0] = 'c';
            } else {
                array_unshift($blocks, array('c', $titles[$items[$id]]));
            }
        }
        $book['blocks'] = array_merge($book['blocks'], $blocks);
    }
    return $book;
}

// Blocks: c - a heading of a chapter, h - a small heading, p - a paragraph
function messagesReaderChapters($blocks)
{
    $chapters = array();
    $new = function ($title) {
        return array('title' => $title, 'chars' => 0, 'count' => 0, 'text' => 0, 'part' => 1, 'body' => array());
    };
    $now = $new('');
    foreach ($blocks as $block) {
        $text = messagesReaderLine($block[1]);
        if ($text == '') {
            continue;
        }
        $long = $now['chars'] > MESSAGES_READER_CHAPTER_MAX;
        if (($block[0] == 'c' && $now['text']) || ($long && $now['text'])) {
            $chapters[] = $now;
            $part = $block[0] == 'c' ? 1 : $now['part'] + 1;
            $now = $new($block[0] == 'c' ? '' : $now['title']);
            $now['part'] = $part;
        }
        if ($block[0] == 'c') {
            $now['title'] = $now['title'] == '' ? $text : messagesReaderJoin(array($now['title'], $text));
        }
        $fragments = messagesReaderFragments($text);
        $now['body'][] = array($block[0] == 'p' ? 'p' : 'h', $fragments);
        $now['chars'] += mb_strlen($text, 'UTF-8');
        $now['count'] += count($fragments);
        $now['text'] += $block[0] == 'p' ? 1 : 0;
    }
    if ($now['body']) {
        $chapters[] = $now;
    }
    foreach ($chapters as $i => $chapter) {
        $title = mb_substr($chapter['title'], 0, 180, 'UTF-8');
        $chapters[$i]['title'] = $title == '' ? '' : $title . ($chapter['part'] > 1 ? ' (' . $chapter['part'] . ')' : '');
        unset($chapters[$i]['text'], $chapters[$i]['part']);
    }
    return $chapters;
}

// Whole sentences of about 120-300 characters: long enough for the speech, short enough not to wait
function messagesReaderFragments($text)
{
    $out = array();
    $now = '';
    foreach (preg_split('/(?<=[.!?\x{2026}\x{3002}\x{FF01}\x{FF1F}])((?:[)\]"\x{00BB}\x{201D}\x{2019}]+)?)\s+(?=["(\[\x{00AB}\x{201C}\x{201E}\x{2013}\x{2014}\-\p{Lu}\p{N}\p{Lo}])/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) as $i => $piece) {
        if ($i % 2) { // the closing quotes
            $now .= $piece;
            continue;
        }
        // initials and short abbreviations do not end a sentence
        $open = $now == '' || mb_strlen($now, 'UTF-8') < 120 || preg_match('/(^|[\s.(])\p{L}{1,2}\.$/u', $now);
        if ($open && mb_strlen($now . $piece, 'UTF-8') <= 300) {
            $now = trim($now . ' ' . $piece);
            continue;
        }
        if ($now != '') {
            $out[] = $now;
        }
        $now = $piece;
        while (mb_strlen($now, 'UTF-8') > 300) {
            $head = mb_substr($now, 0, 300, 'UTF-8');
            $size = preg_match('/^.{80,}[,;:\x{2014}\x{2013}](?=\s)/us', $head, $m) || preg_match('/^.{80,}(?=\s)/us', $head, $m) ? mb_strlen($m[0], 'UTF-8') : 300;
            $out[] = trim(mb_substr($now, 0, $size, 'UTF-8'));
            $now = trim(mb_substr($now, $size, null, 'UTF-8'));
        }
    }
    if ($now != '') {
        $out[] = $now;
    }
    return $out;
}
