<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class RssFeedTest extends TestCase
{
    public function testFeedIsValidXmlAndEscapesContent(): void
    {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__) . '/templates'));

        $xml = $twig->render('rss/feed.xml.twig', [
            'site_url' => 'https://example.com',
            'site_name' => 'A & B',
            'site_description' => 'Test <description>',
            'items' => [[
                'title' => 'PHP & XML <test>',
                'url' => 'https://example.com/post/test',
                'guid' => 'https://example.com/post/test',
                'description' => 'Text & <tags>',
                'author' => 'Автор',
                'date' => date(DATE_RSS),
            ]],
            'last_build_date' => date(DATE_RSS),
        ]);

        $feed = simplexml_load_string($xml);

        self::assertNotFalse($feed);
        self::assertSame('A & B', (string) $feed->channel->title);
        self::assertSame('PHP & XML <test>', (string) $feed->channel->item->title);
        self::assertSame('Text & <tags>', (string) $feed->channel->item->description);
    }
}
