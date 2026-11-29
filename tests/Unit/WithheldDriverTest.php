<?php

declare(strict_types=1);

namespace TimeFrontiers\Sms\Tests\Unit;

use PHPUnit\Framework\TestCase;
use TimeFrontiers\Sms\Driver\AfricasTalkingDriver;
use TimeFrontiers\Sms\Driver\SupportsWithheldContent;
use TimeFrontiers\Sms\Driver\TwilioDriver;
use TimeFrontiers\Sms\Exception\ProviderOutcomeUnknownException;
use TimeFrontiers\Sms\Sms;
use TimeFrontiers\Sms\Tests\Support\FakeDatabase;

final class WithheldDriverTest extends TestCase
{
  private const BODY = 'Your verification code is WHLD-D5M1-9047';

  public function testBuiltInDriversCarryTheMarker(): void
  {
    self::assertTrue((new \ReflectionClass(TwilioDriver::class))->implementsInterface(SupportsWithheldContent::class));
    self::assertTrue((new \ReflectionClass(AfricasTalkingDriver::class))->implementsInterface(SupportsWithheldContent::class));
  }

  public function testTwilioSendsTheTransientBody(): void
  {
    $bodies = [];
    $driver = new TwilioDriver(['sid' => 'AC1', 'token' => 't', 'send_callable' => static function (string $receiver, array $options) use (&$bodies): object {
      $bodies[] = $options['body'];
      return (object) ['sid' => 'SM1', 'price' => '-0.0075', 'priceUnit' => 'USD', 'status' => 'queued'];
    }]);

    $sms = $this->sms(withheld: true);
    $sms->withTransportMessage(self::BODY);
    $result = $driver->send($sms);

    self::assertSame([self::BODY], $bodies);
    self::assertSame('SM1', $result->reference);
    self::assertStringNotContainsString(self::BODY, \print_r($result, true));
  }

  public function testAfricasTalkingSendsTheTransientBody(): void
  {
    $bodies = [];
    $driver = new AfricasTalkingDriver(['app_id' => 'sandbox', 'api_key' => 'k', 'send_callable' => static function (array $payload) use (&$bodies): object {
      $bodies[] = $payload['message'];
      return (object) ['status' => 'success', 'data' => ['SMSMessageData' => ['Recipients' => [[
        'number' => '+12025550170', 'statusCode' => 101, 'messageId' => 'ATX1', 'cost' => 'NGN 2.2000', 'status' => 'Success',
      ]]]]];
    }]);

    $sms = $this->sms(withheld: true);
    $sms->withTransportMessage(self::BODY);
    $result = $driver->send($sms);

    self::assertSame([self::BODY], $bodies);
    self::assertSame('ATX1', $result->reference);
    self::assertStringNotContainsString(self::BODY, \print_r($result, true));
  }

  public function testStoredContentDriversStillReadTheStoredMessage(): void
  {
    $bodies = [];
    $driver = new TwilioDriver(['sid' => 'AC1', 'token' => 't', 'send_callable' => static function (string $receiver, array $options) use (&$bodies): object {
      $bodies[] = $options['body'];
      return (object) ['sid' => 'SM2', 'price' => null, 'priceUnit' => 'USD', 'status' => 'queued'];
    }]);
    $driver->send($this->sms(withheld: false));

    self::assertSame(['hello'], $bodies);
  }

  public function testTransportFailureChainsTheSdkExceptionOnlyForStoredContent(): void
  {
    $throwing = static function (): never {
      throw new \RuntimeException('SDK failed with body ' . self::BODY);
    };
    $twilio = new TwilioDriver(['sid' => 'AC1', 'token' => 't', 'send_callable' => $throwing]);
    $africasTalking = new AfricasTalkingDriver(['app_id' => 'sandbox', 'api_key' => 'k', 'send_callable' => $throwing]);

    foreach ([$twilio, $africasTalking] as $driver) {
      $withheld = $this->sms(withheld: true);
      $withheld->withTransportMessage(self::BODY);
      try {
        $driver->send($withheld);
        self::fail('Expected an unknown outcome.');
      } catch (ProviderOutcomeUnknownException $exception) {
        self::assertNull($exception->getPrevious());
        self::assertStringNotContainsString(self::BODY, $exception->getMessage());
      }

      try {
        $driver->send($this->sms(withheld: false));
        self::fail('Expected an unknown outcome.');
      } catch (ProviderOutcomeUnknownException $exception) {
        self::assertInstanceOf(\RuntimeException::class, $exception->getPrevious());
      }
    }
  }

  public function testWithoutAnAttachedBodyAWithheldRowTransportsNothing(): void
  {
    $sms = $this->sms(withheld: true);
    $sms->withTransportMessage(self::BODY);
    self::assertSame(self::BODY, $sms->transportMessage());
    $sms->withoutTransportMessage();
    self::assertSame('', $sms->transportMessage());
    self::assertSame('', $sms->message());
  }

  private function sms(bool $withheld): Sms
  {
    return Sms::hydrate([
      'id' => 1, 'code' => '828000000000001', 'status' => 'dispatching', 'provider' => 'twilio',
      'idempotency_scope' => 'test', 'idempotency_key_hash' => \str_repeat('x', 32), 'version' => 1,
      'message_id' => null, 'direction' => 'outbound', 'user' => 'SYSTEM', 'batch' => null,
      'sender' => 'TEST', 'receiver' => '+12025550170', 'message' => $withheld ? '' : 'hello',
      '_message_pages' => 1, 'message_encoding' => 'GSM-7', 'fees_currency' => null,
      'fees' => '0.00000000', 'reference' => null, 'meta' => null, 'last_error_code' => null,
      'dispatch_started_at' => null, 'provider_accepted_at' => null, 'reconciled_at' => null,
      'content_expires_at' => null, 'content_redacted_at' => null,
      'content_withheld_at' => $withheld ? '2026-11-29 00:00:00.000000' : null,
      '_created' => '', '_updated' => '',
    ], new FakeDatabase());
  }
}
