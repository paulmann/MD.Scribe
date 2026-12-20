<?php

declare(strict_types=1);

namespace MdViewer\Tests\Feature;

use MdViewer\Core\Logger;
use MdViewer\Files\MarkdownRepository;
use MdViewer\Files\SearchIndex;
use MdViewer\Tests\TestCase;

/**
 * The search template prints `$hit['snippet']` raw — the snippet contract is
 * "escape first, then wrap <mark>". Past the tenth result the fallback used the
 * raw stored excerpt without escaping; a document containing `<` or `&` would
 * have reached the page as markup once the first ten slots filled up.
 */
final class SearchSnippetEscapingTest extends TestCase
{
    private function index(): SearchIndex
    {
        $config = $this->config();
        $logger = new Logger($config, $this->tmpRoot . '/storage');

        return new SearchIndex(
            new MarkdownRepository($config, $logger),
            $logger,
            $this->tmpRoot . '/storage/index',
        );
    }

    public function testSnippetsPastTheTenthResultAreEscapedToo(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            $this->writeContent(
                sprintf('docs/doc-%02d.md', $i),
                "# Doc {$i}\n\nalpha <notatag & more text\n",
            );
        }

        $result = $this->index()->search('alpha', 12);

        self::assertCount(12, $result['results']);
        foreach ($result['results'] as $position => $hit) {
            $snippet = (string) $hit['snippet'];
            self::assertStringContainsString('&lt;notatag', $snippet, 'position ' . $position);
            self::assertStringContainsString('&amp;', $snippet, 'position ' . $position);
            self::assertStringNotContainsString('<notatag', $snippet, 'position ' . $position);
        }
    }
}
