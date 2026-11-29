<?php

declare(strict_types=1);

namespace TimeFrontiers\Sms\Tests\Unit;

use PHPUnit\Framework\TestCase;
use TimeFrontiers\Sms\Config\SmsConfig;
use TimeFrontiers\Sms\Dto\WebhookRequest;
use TimeFrontiers\Sms\ErrorCode;
use TimeFrontiers\Sms\Exception\ProviderOutcomeUnknownException;
use TimeFrontiers\Sms\Exception\ProviderRejectedException;
use TimeFrontiers\Sms\Exception\WithheldContentDiagnostic;
use TimeFrontiers\Sms\Result\DeliveryReportResult;
use TimeFrontiers\Sms\Result\SendResult;
use TimeFrontiers\Sms\Service\SmsService;
use TimeFrontiers\Sms\Sms;
use TimeFrontiers\Sms\Tests\Support\FakeDatabase;
use TimeFrontiers\Sms\Tests\Support\FakeDriver;
use TimeFrontiers\Sms\Tests\Support\RecordingWithheldDriver;

final class WithheldContentTest extends TestCase
{
  private const MARKER = 'WHLD-Q7Z3-4829153';
  private const BODY = 'Your verification code is ' . self::MARKER;

  /** The exact v1.1.0 stored-content insert, kept to prove default sends are unchanged. */
  private const V110_INSERT = "INSERT INTO `messaging`.`sms` (`code`, `status`, `provider`, `idempotency_scope`, `idempotency_key_hash`, `version`, `message_id`, `direction`, `user`, `batch`, `sender`, `receiver`, `message`, `_message_pages`, `message_encoding`, `fees`, `content_expires_at`) VALUES (?, 'pending', ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, '0.00000000', CURRENT_TIMESTAMP(6) + INTERVAL ? DAY)";

  /** @var list<string> */
  private array $logs = [];
  /** @var list<\Throwable> */
  private array $logged = [];
  /** @var list<array<string, scalar|null>> */
  private array $logContexts = [];

  public function testWithheldSendTransportsExactBodyAndStoresNone(): void
  {
    [$service, $database, $driver] = $this->service();
    $result = $service->send($this->withheld());

    self::assertSame(SendResult::ACCEPTED, $result->outcome);
    self::assertTrue($result->succeeded());
    self::assertSame([self::BODY], $driver->transportMessages);
    self::assertSame([''], $driver->storedMessages);
    self::assertNotNull($driver->withheldAt[0]);

    $rows = $database->smsRows();
    self::assertCount(1, $rows);
    $row = $rows[(int) \array_key_first($rows)];
    self::assertSame('', $row['message']);
    self::assertNotNull($row['content_withheld_at']);
    self::assertSame('+12025550170', $row['receiver']);
    self::assertSame('sent', $row['status']);

    self::assertNotNull($result->sms);
    self::assertSame('', $result->sms->message());
    self::assertNotNull($result->sms->contentWithheldAt());
    self::assertSame('', $result->sms->transportMessage());
    self::assertNoMarker($this->everything($database, $result));
  }

  public function testTransientBodyIsDroppedAfterTheDriverCallReturnsOrThrows(): void
  {
    [$service, , $driver] = $this->service();
    $service->send($this->withheld());
    self::assertNotNull($driver->lastSms);
    self::assertSame('', $driver->lastSms->transportMessage());

    [$service, , $driver] = $this->service();
    $driver->sendException = new \RuntimeException('provider crashed');
    $service->send($this->withheld());
    self::assertNotNull($driver->lastSms);
    self::assertSame('', $driver->lastSms->transportMessage());
  }

  public function testEntityRenderingsDuringTheDriverCallNeverContainTheBody(): void
  {
    [$service, , $driver] = $this->service();
    $service->send($this->withheld());

    self::assertCount(1, $driver->entityRenderings);
    self::assertNoMarker($driver->entityRenderings[0]);
  }

  public function testWithheldSendRequiresAnIdempotencyKey(): void
  {
    [$service, $database, $driver] = $this->service();
    $request = $this->withheld();
    unset($request['idempotency_key']);
    $result = $service->send($request);

    self::assertSame(SendResult::VALIDATION_FAILED, $result->outcome);
    self::assertArrayHasKey('idempotency_key', $result->errors);
    self::assertSame([], $database->smsRows());
    self::assertSame([], $database->executed);
    self::assertSame(0, $driver->sendCount);
    self::assertNoMarker(\print_r($result, true));
  }

  public function testStoreContentMustBeABoolean(): void
  {
    [$service, $database] = $this->service();
    $request = $this->withheld();
    $request['store_content'] = 'false';
    $result = $service->send($request);

    self::assertSame(SendResult::VALIDATION_FAILED, $result->outcome);
    self::assertArrayHasKey('store_content', $result->errors);
    self::assertSame([], $database->smsRows());
  }

  public function testDriverWithoutMarkerIsRefusedBeforeAnyRowIsWritten(): void
  {
    $database = new FakeDatabase();
    $driver = new FakeDriver();
    $service = new SmsService($database, SmsConfig::fromArray([
      'db_name' => 'messaging', 'default_driver' => 'fake', 'default_sender' => 'TEST',
      'drivers' => ['fake' => ['driver' => $driver, 'default_sender' => 'TEST']],
    ]));
    $result = $service->send($this->withheld());

    self::assertSame(SendResult::REJECTED, $result->outcome);
    self::assertArrayHasKey(ErrorCode::CONFIGURATION_INVALID, $result->errors);
    self::assertSame(0, $driver->sendCount);
    self::assertSame([], $database->smsRows());
    self::assertSame([], $database->executed);

    // The same unmarked driver still serves stored-content sends.
    self::assertSame(SendResult::ACCEPTED, $service->send($this->stored())->outcome);
  }

  public function testReplayOfTheSameWithheldRequestDoesNotCallTheProviderAgain(): void
  {
    [$service, $database, $driver] = $this->service();
    self::assertSame(SendResult::ACCEPTED, $service->send($this->withheld())->outcome);
    $replay = $service->send($this->withheld());

    self::assertSame(SendResult::REPLAYED, $replay->outcome);
    self::assertTrue($replay->succeeded());
    self::assertSame(1, $driver->sendCount);
    self::assertCount(1, $database->smsRows());
  }

  public function testWithheldReplaySkipsTheBodyBecauseTheKeyNamesOneMessage(): void
  {
    [$service, , $driver] = $this->service();
    $service->send($this->withheld());
    $changed = $this->withheld();
    $changed['message'] = 'Your verification code is 0000000';
    $replay = $service->send($changed);

    self::assertSame(SendResult::REPLAYED, $replay->outcome);
    self::assertSame(1, $driver->sendCount);
  }

  public function testReusedKeyWithDifferentFactsConflicts(): void
  {
    $changes = [
      'receiver' => ['receiver' => '+12025550171'],
      'sender' => ['sender' => 'OTHER'],
      'user' => ['user' => 'USER2'],
      'batch' => ['batch' => 'BATCH2'],
      'message_id' => ['message_id' => 7],
    ];
    foreach ($changes as $label => $change) {
      [$service, $database, $driver] = $this->service();
      $service->send($this->withheld());
      $result = $service->send([...$this->withheld(), ...$change]);

      self::assertSame(SendResult::REJECTED, $result->outcome, $label);
      self::assertArrayHasKey(ErrorCode::IDEMPOTENCY_CONFLICT, $result->errors, $label);
      self::assertSame(1, $driver->sendCount, $label);
      self::assertCount(1, $database->smsRows(), $label);
    }
  }

  public function testWithheldAndStoredRequestsNeverMatchEachOther(): void
  {
    [$service, , $driver] = $this->service();
    $service->send($this->withheld());
    $stored = $service->send($this->stored());
    self::assertSame(SendResult::REJECTED, $stored->outcome);
    self::assertArrayHasKey(ErrorCode::IDEMPOTENCY_CONFLICT, $stored->errors);

    [$service, , $driver2] = $this->service();
    $service->send($this->stored());
    $withheld = $service->send($this->withheld());
    self::assertSame(SendResult::REJECTED, $withheld->outcome);
    self::assertArrayHasKey(ErrorCode::IDEMPOTENCY_CONFLICT, $withheld->errors);

    self::assertSame(1, $driver->sendCount);
    self::assertSame(1, $driver2->sendCount);
  }

  public function testConcurrentClaimOwnerMakesTheRetryInFlight(): void
  {
    [$service, $database, $driver] = $this->service();
    $database->failNext("SET `status` = 'dispatching'");
    self::assertSame(SendResult::INFRASTRUCTURE_FAILED, $service->send($this->withheld())->outcome);
    $id = \array_key_first($database->smsRows());
    self::assertIsInt($id);
    $row = $database->smsRows()[$id];
    $row['status'] = 'dispatching';
    ++$row['version'];
    $database->replaceSmsRow($id, $row);

    $retry = $service->send($this->withheld());
    self::assertSame(SendResult::IN_FLIGHT, $retry->outcome);
    self::assertSame(0, $driver->sendCount);
  }

  public function testCrashAfterInsertLeavesNoBodyAndRecoveryNeverResends(): void
  {
    [$service, $database, $driver] = $this->service();
    $database->failNext("SET `status` = 'dispatching'");
    $crashed = $service->send($this->withheld());
    self::assertSame(SendResult::INFRASTRUCTURE_FAILED, $crashed->outcome);
    self::assertSame(0, $driver->sendCount);
    $id = \array_key_first($database->smsRows());
    self::assertIsInt($id);
    self::assertSame('pending', $database->smsRows()[$id]['status']);
    self::assertSame('', $database->smsRows()[$id]['message']);
    self::assertNoMarker(\serialize($database->smsRows()) . \serialize($database->executed));

    // A crash after the claim leaves a dispatching row with no reference.
    $row = $database->smsRows()[$id];
    $row['status'] = 'dispatching';
    ++$row['version'];
    $database->replaceSmsRow($id, $row);
    $report = $service->recoverStale(false);
    self::assertSame('manual_missing_provider_reference', $report->items[0]['action']);
    self::assertSame(0, $driver->sendCount);
  }

  public function testPendingWithheldRowIsCompletedOnlyByASameKeyRetryCarryingItsBody(): void
  {
    [$service, $database, $driver] = $this->service();
    $database->failNext("SET `status` = 'dispatching'");
    $service->send($this->withheld());

    $retry = $service->send($this->withheld());
    self::assertSame(SendResult::ACCEPTED, $retry->outcome);
    self::assertSame([self::BODY], $driver->transportMessages);
    self::assertCount(1, $database->smsRows());
    self::assertNoMarker(\serialize($database->smsRows()));
  }

  public function testUnknownOutcomeLogsABodyFreeStandIn(): void
  {
    [$service, $database, $driver] = $this->service();
    $driver->sendException = new ProviderOutcomeUnknownException(
      'timeout',
      new \RuntimeException('Provider echoed the payload: ' . self::BODY),
    );
    $result = $service->send($this->withheld());

    self::assertSame(SendResult::UNKNOWN, $result->outcome);
    self::assertSame('unknown', $result->sms?->status());
    self::assertCount(1, $this->logged);
    self::assertInstanceOf(WithheldContentDiagnostic::class, $this->logged[0]);
    self::assertNull($this->logged[0]->getPrevious());
    self::assertSame([], $this->logged[0]->getTrace());
    self::assertSame(
      [ProviderOutcomeUnknownException::class, \RuntimeException::class],
      $this->logged[0]->originalClasses,
    );
    self::assertTrue($this->logContexts[0]['content_withheld']);
    self::assertSame('fake', $this->logContexts[0]['provider']);
    self::assertNoMarker($this->everything($database, $result));
  }

  public function testRejectedAndUnexpectedThrowablesAreRedacted(): void
  {
    foreach ([new ProviderRejectedException('definite'), new \Error(self::BODY)] as $exception) {
      $this->logs = $this->logged = $this->logContexts = [];
      [$service, $database, $driver] = $this->service();
      $driver->sendException = $exception;
      $result = $service->send($this->withheld());

      self::assertContains($result->outcome, [SendResult::REJECTED, SendResult::UNKNOWN]);
      self::assertInstanceOf(WithheldContentDiagnostic::class, $this->loggedAt(0));
      self::assertNoMarker($this->everything($database, $result));
    }
  }

  public function testConfigurationFailureForAWithheldRequestIsRedacted(): void
  {
    [$service, $database] = $this->service();
    $result = $service->send([...$this->withheld(), 'driver' => 'missing']);

    self::assertSame(SendResult::REJECTED, $result->outcome);
    self::assertInstanceOf(WithheldContentDiagnostic::class, $this->logged[0]);
    self::assertSame([], $database->smsRows());
    self::assertNoMarker($this->everything($database, $result));
  }

  public function testRedactionEndsWithTheWithheldSend(): void
  {
    [$service, , $driver] = $this->service();
    $service->send($this->withheld());

    $original = new ProviderOutcomeUnknownException('timeout');
    $driver->sendException = $original;
    $service->send([...$this->stored(), 'idempotency_key' => 'stored-after-withheld']);

    $last = \count($this->logged) - 1;
    self::assertSame($original, $this->loggedAt($last));
    self::assertArrayNotHasKey('content_withheld', $this->logContexts[$last] ?? ['content_withheld' => 'missing log']);
  }

  public function testBuiltInTwilioDriverSendsTheBodyAndItsFeeLogIsRedacted(): void
  {
    $captured = [];
    $database = new FakeDatabase();
    $service = new SmsService($database, SmsConfig::fromArray([
      'db_name' => 'messaging', 'default_driver' => 'twilio',
      'logger' => $this->logger(),
      'drivers' => ['twilio' => [
        'sid' => 'AC123', 'token' => 'token', 'default_sender' => 'TEST',
        'send_callable' => static function (string $receiver, array $options) use (&$captured): object {
          $captured[] = $options['body'];
          return (object) ['sid' => 'SM-W', 'price' => 'not-a-fee', 'priceUnit' => 'USD', 'status' => 'queued'];
        },
      ]],
    ]));
    $result = $service->send($this->withheld());

    self::assertSame(SendResult::ACCEPTED, $result->outcome);
    self::assertSame([self::BODY], $captured);
    self::assertSame('twilio_fee_parse_failed', $this->logs[0]);
    self::assertInstanceOf(WithheldContentDiagnostic::class, $this->logged[0]);
    self::assertTrue($this->logContexts[0]['content_withheld']);
    self::assertNoMarker($this->everything($database, $result));
  }

  public function testBuiltInAfricasTalkingTransportFailureIsRedacted(): void
  {
    $captured = [];
    $database = new FakeDatabase();
    $service = new SmsService($database, SmsConfig::fromArray([
      'db_name' => 'messaging', 'default_driver' => 'africastalking',
      'logger' => $this->logger(),
      'drivers' => ['africastalking' => [
        'app_id' => 'sandbox', 'api_key' => 'key', 'default_sender' => 'TEST',
        'send_callable' => static function (array $payload) use (&$captured): object {
          $captured[] = $payload['message'];
          throw new \RuntimeException('transport failed for ' . $payload['message']);
        },
      ]],
    ]));
    $result = $service->send($this->withheld());

    self::assertSame(SendResult::UNKNOWN, $result->outcome);
    self::assertSame([self::BODY], $captured);
    self::assertInstanceOf(WithheldContentDiagnostic::class, $this->logged[0]);
    self::assertSame([ProviderOutcomeUnknownException::class], $this->logged[0]->originalClasses);
    self::assertNoMarker($this->everything($database, $result));
  }

  public function testDeliveryWebhookUpdatesAWithheldSms(): void
  {
    [$service] = $this->service();
    $sent = $service->send($this->withheld());
    self::assertSame('sent', $sent->sms?->status());

    $result = $service->processDeliveryReport('fake', new WebhookRequest('{}', ['content-type' => 'application/json'], 'POST', 'https://example.com/hook', '192.0.2.1'));
    self::assertSame(DeliveryReportResult::UPDATED, $result->outcome);
    self::assertSame('delivered', $result->sms?->status());
    self::assertNotNull($result->sms->contentWithheldAt());
  }

  public function testRetentionPurgeStillRedactsTheReceiverAndReplayStillMatches(): void
  {
    [$service, $database, $driver] = $this->service(retentionDays: 1);
    $sent = $service->send($this->withheld());
    $id = (int) $sent->sms?->id();
    $row = $database->smsRows()[$id];
    self::assertNotNull($row['content_expires_at']);
    $row['content_expires_at'] = '2020-01-01 00:00:00';
    $database->replaceSmsRow($id, $row);

    self::assertSame('redacted', $service->purgeExpiredContent(false)->items[0]['action']);
    self::assertSame('', $database->smsRows()[$id]['receiver']);
    self::assertNotNull($database->smsRows()[$id]['content_redacted_at']);
    self::assertNotNull($database->smsRows()[$id]['content_withheld_at']);

    self::assertSame(SendResult::REPLAYED, $service->send($this->withheld())->outcome);
    self::assertSame(1, $driver->sendCount);
  }

  public function testDefaultSendIsUnchanged(): void
  {
    [$service, $database, $driver] = $this->service();
    $result = $service->send($this->stored());

    self::assertSame(SendResult::ACCEPTED, $result->outcome);
    self::assertSame(self::V110_INSERT, $database->executed[0][0]);
    self::assertSame('hello', $database->executed[0][1][10]);
    $row = $database->smsRows()[(int) $result->sms?->id()];
    self::assertArrayNotHasKey('content_withheld_at', $row);
    self::assertSame('hello', $row['message']);
    self::assertSame(['hello'], $driver->transportMessages);
    self::assertSame(['hello'], $driver->storedMessages);
    self::assertNull($result->sms?->contentWithheldAt());
    self::assertSame('hello', $result->sms?->transportMessage());

    $driver->sendResult = new \TimeFrontiers\Sms\Dto\ProviderSendResult('fake', 'REF-W2', 'TEST', '0.12500000', 'USD');
    $explicit = $service->send([...$this->stored(), 'idempotency_key' => 'explicit', 'store_content' => true]);
    self::assertSame(SendResult::ACCEPTED, $explicit->outcome);
    $inserts = \array_values(\array_filter(
      $database->executed,
      static fn(array $statement): bool => \str_starts_with($statement[0], 'INSERT INTO'),
    ));
    self::assertCount(2, $inserts);
    self::assertSame(self::V110_INSERT, $inserts[1][0]);
  }

  public function testFacadeCompatibilityErrorsCarryNoBody(): void
  {
    $request = $this->withheld();
    unset($request['idempotency_key']);
    [$service] = $this->service();
    $result = $service->send($request);
    self::assertNoMarker(\json_encode($result->errors, JSON_THROW_ON_ERROR));
  }

  public function testTransportMessageCanOnlyBeAttachedToAWithheldRow(): void
  {
    $this->expectException(\LogicException::class);
    Sms::hydrate(['id' => 1, 'message' => 'stored'], new FakeDatabase())->withTransportMessage(self::BODY);
  }

  public function testDiagnosticStandInHasNoOriginalDetail(): void
  {
    $original = new \RuntimeException(self::BODY, 0, new \LogicException(self::BODY));
    $standIn = WithheldContentDiagnostic::from('code', $original);

    self::assertSame([\RuntimeException::class, \LogicException::class], $standIn->originalClasses);
    self::assertSame('code', $standIn->errorCode);
    self::assertNull($standIn->getPrevious());
    self::assertSame([], $standIn->getTrace());
    self::assertNoMarker((string) $standIn . \print_r($standIn, true));
    self::assertSame($standIn, WithheldContentDiagnostic::from('other', $standIn));
  }

  private function loggedAt(int $index): \Throwable
  {
    return $this->logged[$index] ?? self::fail("No log entry at {$index}.");
  }

  private static function assertNoMarker(string $haystack): void
  {
    self::assertStringNotContainsString(self::MARKER, $haystack);
  }

  /** Every place a withheld body could surface after a send. */
  private function everything(FakeDatabase $database, SendResult $result): string
  {
    return \serialize($database->smsRows())
      . \print_r($database->smsRows(), true)
      . \serialize($database->executed)
      . \print_r($result, true)
      . \var_export($result, true)
      . \json_encode($result->errors, JSON_THROW_ON_ERROR)
      . \implode("\n", $this->logs);
  }

  /** @return \Closure(string, \Throwable, array<string, scalar|null>): void */
  private function logger(): \Closure
  {
    return function (string $code, \Throwable $exception, array $context = []): void {
      $rendered = $code . \json_encode($context, JSON_THROW_ON_ERROR) . (string) $exception . \print_r($exception, true);
      for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
        $rendered .= $current->getMessage() . \print_r($current->getTrace(), true) . $current->getTraceAsString();
      }
      $this->logs[] = $code;
      $this->logs[] = $rendered;
      $this->logged[] = $exception;
      $this->logContexts[] = $context;
    };
  }

  /** @return array{SmsService, FakeDatabase, RecordingWithheldDriver} */
  private function service(?int $retentionDays = null): array
  {
    $database = new FakeDatabase();
    $driver = new RecordingWithheldDriver();
    $options = [
      'db_name' => 'messaging', 'default_driver' => 'fake', 'default_sender' => 'TEST',
      'logger' => $this->logger(),
      'drivers' => ['fake' => ['driver' => $driver, 'default_sender' => 'TEST', 'allowed_senders' => ['TEST', 'OTHER']]],
    ];
    if ($retentionDays !== null) $options['content_retention_days'] = $retentionDays;
    return [new SmsService($database, SmsConfig::fromArray($options)), $database, $driver];
  }

  /** @return array<string, mixed> */
  private function withheld(): array
  {
    return [
      'receiver' => '+12025550170', 'message' => self::BODY,
      'idempotency_key' => 'otp:challenge-42', 'store_content' => false,
    ];
  }

  /** @return array<string, mixed> */
  private function stored(): array
  {
    return [
      'receiver' => '+12025550170', 'message' => 'hello',
      'idempotency_key' => 'otp:challenge-42',
    ];
  }
}
