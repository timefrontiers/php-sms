<?php

declare(strict_types=1);

namespace TimeFrontiers\Sms\Tests\Unit;

use PHPUnit\Framework\TestCase;
use TimeFrontiers\Sms\Config\SmsConfig;
use TimeFrontiers\Sms\Dto\SendRequest;
use TimeFrontiers\Sms\Exception\SendValidationException;

final class WithheldSendRequestTest extends TestCase
{
  private const MARKER = 'WHLD-R2K8-5530117';

  public function testWithheldBodyIsReadableOnlyThroughTheReader(): void
  {
    $request = $this->withheld("Code\r\n" . self::MARKER);

    self::assertFalse($request->storeContent);
    self::assertSame('', $request->message);
    self::assertSame("Code\n" . self::MARKER, $request->transportMessage());
    self::assertSame(1, $request->messageSegments);
    self::assertSame('GSM-7', $request->messageEncoding);
  }

  public function testWithheldRequestRenderingsNeverContainTheBody(): void
  {
    $request = $this->withheld(self::MARKER);

    \ob_start();
    \var_dump($request);
    $dump = (string) \ob_get_clean();
    $rendered = $dump
      . \print_r($request, true)
      . \var_export($request, true)
      . (string) \json_encode($request);
    self::assertStringNotContainsString(self::MARKER, $rendered);
    self::assertStringContainsString('[WITHHELD]', \print_r($request, true));

    try {
      \serialize($request);
      self::fail('A withheld request must not serialize.');
    } catch (\LogicException $exception) {
      self::assertStringNotContainsString(self::MARKER, $exception->getMessage());
    }
  }

  public function testStoredContentRequestStillRoundTripsThroughSerialization(): void
  {
    $request = SendRequest::fromArray([
      'receiver' => '+12025550170', 'message' => 'hello', 'idempotency_key' => 'k1',
      'batch' => 'B1', 'message_id' => 9,
    ], $this->config());
    $copy = \unserialize(\serialize($request));

    self::assertInstanceOf(SendRequest::class, $copy);
    self::assertTrue($copy->storeContent);
    self::assertSame('hello', $copy->message);
    self::assertSame('hello', $copy->transportMessage());
    self::assertSame($request->idempotencyKeyHash, $copy->idempotencyKeyHash);
    self::assertSame(9, $copy->messageId);
    self::assertSame('B1', $copy->batch);
  }

  public function testWithheldRequestValidatesTheBodyAndRequiresAKey(): void
  {
    try {
      SendRequest::fromArray(['receiver' => '+12025550170', 'message' => '   ', 'store_content' => false], $this->config());
      self::fail('Expected validation failure.');
    } catch (SendValidationException $exception) {
      self::assertArrayHasKey('message', $exception->errors());
      self::assertArrayHasKey('idempotency_key', $exception->errors());
    }

    try {
      SendRequest::fromArray([
        'receiver' => '+12025550170', 'message' => \str_repeat('a', 2000),
        'store_content' => false, 'idempotency_key' => 'k',
      ], $this->config());
      self::fail('Expected validation failure.');
    } catch (SendValidationException $exception) {
      self::assertArrayHasKey('message', $exception->errors());
      self::assertStringNotContainsString(\str_repeat('a', 50), \json_encode($exception->errors(), JSON_THROW_ON_ERROR));
    }
  }

  public function testSendValidationTraceRedactsTheInputArray(): void
  {
    try {
      SendRequest::fromArray(['receiver' => 'bad', 'message' => self::MARKER, 'store_content' => false], $this->config());
      self::fail('Expected validation failure.');
    } catch (SendValidationException $exception) {
      self::assertStringNotContainsString(self::MARKER, \print_r($exception->getTrace(), true) . (string) $exception);
    }
  }

  private function withheld(string $message): SendRequest
  {
    return SendRequest::fromArray([
      'receiver' => '+12025550170', 'message' => $message,
      'idempotency_key' => 'otp:1', 'store_content' => false,
    ], $this->config());
  }

  private function config(): SmsConfig
  {
    return SmsConfig::fromArray([
      'db_name' => 'messaging',
      'default_driver' => 'fake',
      'drivers' => ['fake' => new \stdClass()],
      'default_sender' => 'TEST',
    ]);
  }
}
