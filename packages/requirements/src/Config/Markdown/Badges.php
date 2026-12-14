<?php

declare(strict_types=1);

namespace Requirements\Config\Markdown;

use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use Requirements\Input\InvalidInputException;
use stdClass;

/**
 * Reads and writes the badge rows that carry a card's kind, status, origin, category and labels.
 *
 * A badge is an image whose alt text is the value. Its role comes from the image title, or
 * from the path of a static shields.io badge, and is a label otherwise.
 */
final class Badges
{
    /**
     * @var array<string, array<string, array{url: string, title: ?string}>> The images read, by field and value
     */
    public array $images = [];

    /**
     * Tells whether a block is a badge row.
     *
     * @param Node $node The block
     *
     * @return bool True for a paragraph starting with an image
     */
    public static function isParagraph(Node $node): bool
    {
        return $node instanceof Paragraph && $node->firstChild() instanceof Image;
    }

    /**
     * Reads a badge row into the item.
     *
     * @param Node $node The badge row
     * @param stdClass $item The item being read
     *
     * @throws InvalidInputException When the row holds anything but images, a value is empty, repeated or contradicts its static image
     */
    public function read(Node $node, stdClass $item): void
    {
        foreach ($node->children() as $image) {
            if ($image instanceof Newline || ($image instanceof Text && trim($image->getLiteral(), " \n\r\t\v\x00") === '')) {
                continue;
            }
            if (!$image instanceof Image || $image->getUrl() === '') {
                throw new InvalidInputException('The badge row must contain only images with nonempty destinations.');
            }
            $value = Nodes::text($image);
            if (trim($value, " \n\r\t\v\x00") === '') {
                throw new InvalidInputException('Badge alt text must contain its attribute value.');
            }
            $field = self::field($image->getUrl(), $image->getTitle());
            StaticBadge::validate($image->getUrl(), $field, $value);
            if ($field === 'label') {
                $labels = $item->labels ?? [];
                if (!is_array($labels) || in_array($value, $labels, true)) {
                    throw new InvalidInputException('Label badges must be unique.');
                }
                $item->labels = [...$labels, $value];
            } else {
                if (property_exists($item, $field)) {
                    throw new InvalidInputException("Duplicate '$field' badge or field.");
                }
                $item->{$field} = $value;
            }
            $this->images[$field][$value] = ['url' => $image->getUrl(), 'title' => $image->getTitle()];
        }
    }

    /**
     * Decides which field a badge sets.
     *
     * @param string $url The image URL
     * @param string|null $title The image title
     *
     * @return string kind, status, origin, category or label
     *
     * @throws InvalidInputException When the title names another field
     */
    public static function field(string $url, ?string $title): string
    {
        if ($title !== null) {
            if (!in_array($title, ['kind', 'status', 'origin', 'category', 'label'], true)) {
                throw new InvalidInputException('A custom badge title must be kind, status, origin, category or label.');
            }
            return $title;
        }
        if (parse_url($url, PHP_URL_HOST) === 'img.shields.io' && preg_match('~^/badge/(kind|status|origin|category|label)-~', (string) parse_url($url, PHP_URL_PATH), $match) === 1) {
            return $match[1];
        }
        return 'label';
    }

    /**
     * Writes a badge.
     *
     * @param string $field The field the badge sets
     * @param string $value The value
     * @param array{url: string, title: ?string}|null $image The image read for this value, or null for a new static badge
     *
     * @return string The Markdown image
     */
    public static function render(string $field, string $value, ?array $image): string
    {
        $color = $field === 'status' && $value === 'unsupported' ? 'orange' : 'blue';
        $url = $image['url'] ?? ('https://img.shields.io/badge/' . $field . '-' . rawurlencode(str_replace(['-', '_'], ['--', '__'], $value)) . '-' . $color);
        $title = isset($image['title']) ? ' "' . str_replace('"', '&quot;', $image['title']) . '"' : '';
        return '![' . Nodes::escape($value) . '](' . Nodes::destination($url) . $title . ')';
    }
}
