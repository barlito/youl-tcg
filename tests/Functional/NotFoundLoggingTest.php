<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Monolog\Handler\TestHandler;
use Monolog\Level;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Scanner hits (404/405) must not be logged at error level, otherwise they
 * drown the real errors in the log triage.
 */
final class NotFoundLoggingTest extends WebTestCase
{
    public function testUnknownRouteIsNotLoggedAsError(): void
    {
        $client = self::createClient();
        $client->request('GET', '/wp-admin/setup-config.php');

        self::assertResponseStatusCodeSame(404);

        /** @var TestHandler $handler */
        $handler = self::getContainer()->get('monolog.handler.request_spy');
        $this->assertTrue($handler->hasRecords(Level::Debug), 'The 404 should still be recorded at a low level.');
        $this->assertFalse($handler->hasRecords(Level::Error), 'A 404 must not reach the error level.');
    }
}
