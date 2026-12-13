<?php

declare(strict_types=1);

use Requirements\Source\Unit;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Yaml\Yaml;

require __DIR__ . '/../../../requirements/vendor/autoload.php';

if ($argc !== 3 || !is_dir($argv[1]) || !is_dir($argv[2])) {
    fwrite(STDERR, "Usage: php extract.php PHP_WEB_DIRECTORY OUTPUT_DIRECTORY\n");
    exit(1);
}

/**
 * Read the static markup from PhD without executing the PHP in a generated page.
 * The surrounding elements follow web-php's header.inc and shared-manual.inc.
 */
function manualPage(string $path): string
{
    if (!is_file($path) || !is_readable($path)) {
        throw new RuntimeException("Missing PhD page $path.");
    }
    $html = '';
    foreach (token_get_all(file_get_contents($path)) as $token) {
        if (is_array($token) && $token[0] === T_INLINE_HTML) {
            $html .= $token[1];
        }
    }

    return '<!doctype html><html><body><div id="goto"></div><div id="breadcrumbs"></div>'
        . '<div id="layout"><section id="layout-content"><div class="page-tools"></div>'
        . $html . '</section></div></body></html>';
}

/**
 * @return array<string, string> Normalized text at each location used by requirements
 */
function manualUnits(Crawler $nodes): array
{
    $units = [];
    foreach ($nodes as $node) {
        $units[$node->getNodePath()] = Unit::normalize($node->textContent);
    }

    return $units;
}

/**
 * Keep selected text, its ancestors and the positions of same-tag siblings.
 * For example, methods share list positions with functions in the manual index.
 * @param SplObjectStorage<DOMElement, bool> $keep True for a selected element, false for an ancestor
 */
function excerpt(DOMElement $node, SplObjectStorage $keep): string
{
    $tag = $node->tagName;
    $html = in_array($tag, ['div', 'ul', 'li', 'dt', 'tr'], true) ? "\n<$tag" : "<$tag";
    foreach (['id', 'class', 'href'] as $name) {
        if ($node->hasAttribute($name) && ($name !== 'class' || in_array($tag, ['table', 'ul'], true))) {
            $html .= ' ' . $name . '="' . htmlspecialchars($node->getAttribute($name)) . '"';
        }
    }
    $html .= '>';
    if ($keep[$node]) {
        return $html . htmlspecialchars(Unit::normalize($node->textContent)) . "</$tag>";
    }

    $tags = [];
    foreach ($node->childNodes as $child) {
        if (isset($keep[$child])) {
            $tags[$child->nodeName] = true;
        }
    }
    foreach ($node->childNodes as $child) {
        if ($child instanceof DOMElement && isset($tags[$child->tagName])) {
            $html .= isset($keep[$child]) ? excerpt($child, $keep) : "<$child->tagName></$child->tagName>";
        }
    }

    return $html . "</$tag>";
}

function extractPage(string $directory, string $uri, string $selector): string
{
    $page = new Crawler();
    $page->addHtmlContent(manualPage($directory . '/' . basename($uri)));
    $selected = $page->filter($selector);
    if ($selected->count() === 0) {
        throw new RuntimeException("No units selected from $uri.");
    }
    $keep = new SplObjectStorage();
    foreach ($selected as $node) {
        $keep[$node] = true;
        for ($parent = $node->parentNode; $parent instanceof DOMElement && !isset($keep[$parent]); $parent = $parent->parentNode) {
            $keep[$parent] = false;
        }
    }
    $html = "<!doctype html>\n<!-- PHP Manual. Copyright PHP Documentation Group. Source $uri\n"
        . "     CC BY 3.0 or later (https://creativecommons.org/licenses/by/3.0/).\n"
        . "     Extracted and normalized for Deriver. See README.md for revisions and reproduction. -->\n"
        . excerpt($page->getNode(0), $keep) . "\n";
    $check = new Crawler();
    $check->addHtmlContent($html);
    if (manualUnits($selected) !== manualUnits($check->filter($selector))) {
        throw new RuntimeException("Extraction changed the selected text or locations for $uri.");
    }

    return $html;
}

$pages = [];
foreach (glob(dirname(__DIR__) . '/*.yaml') as $file) {
    $source = Yaml::parseFile($file)['source'];
    $pages[$source['id']] = extractPage($argv[1], $source['uri'], $source['selector']);
}
foreach ($pages as $id => $html) {
    $output = $argv[2] . '/' . $id . '.html';
    if (file_put_contents($output, $html) !== strlen($html)) {
        throw new RuntimeException("Cannot write $output.");
    }
    echo hash('sha256', $html) . '  ' . $output . "\n";
}
