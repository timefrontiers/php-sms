<?php

declare(strict_types=1);

namespace TimeFrontiers\Sms\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TimeFrontiers\SQLDatabase;
use TimeFrontiers\Sms\Config\SmsConfig;
use TimeFrontiers\Sms\Dto\ProviderSendResult;
use TimeFrontiers\Sms\Dto\WebhookRequest;
use TimeFrontiers\Sms\ErrorCode;
use TimeFrontiers\Sms\Exception\ProviderOutcomeUnknownException;
use TimeFrontiers\Sms\Result\DeliveryReportResult;
use TimeFrontiers\Sms\Result\SendResult;
use TimeFrontiers\Sms\Service\SmsService;
use TimeFrontiers\Sms\Tests\Support\RecordingWithheldDriver;

final class WithheldContentIntegrationTest extends TestCase
{
  private const MARKER = 'WHLD-INTG-7731905';
  private const STORED_MARKER = 'STORED-INTG-2210';

  /** @var list<string> */
  private array $logs = [];

  #[DataProvider('drivers')]
  public function testNoTableOrLogHoldsAWithheldBody(string $databaseDriver): void
  {
    $settings = $this->settings();
    $this->installFresh($settings);
    $connection = $this->connection($settings, $databaseDriver);
    $driver = new RecordingWithheldDriver();
    $service = $this->service($connection, $settings['database'], $driver, retentionDays: 30);

    $accepted = $service->send($this->withheld('accepted'));
    self::assertSame(SendResult::ACCEPTED, $accepted->outcome);
    self::assertSame(['Code ' . self::MARKER . ' accepted'], $driver->transportMessages);

    $delivered = $service->processDeliveryReport('fake', new WebhookRequest('{}', ['content-type' => 'application/json'], 'POST', 'https://example.com/hook', '192.0.2.1'));
    self::assertSame(DeliveryReportResult::UPDATED, $delivered->outcome);

    $driver->sendResult = new ProviderSendResult('fake', 'REF-W2', 'TEST', '0.10000000', 'USD');
    $driver->sendException = new ProviderOutcomeUnknownException('timeout', new \RuntimeException('echo ' . self::MARKER));
    $unknown = $service->send($this->withheld('unknown'));
    self::assertSame(SendResult::UNKNOWN, $unknown->outcome);

    $driver->sendException = null;
    $driver->sendResult = new ProviderSendResult('fake', 'REF-S1', 'TEST', '0.10000000', 'USD');
    $stored = $service->send([
      'receiver' => '+12025550170', 'message' => 'Stored ' . self::STORED_MARKER,
      'idempotency_key' => $databaseDriver . '-stored',
    ]);
    self::assertSame(SendResult::ACCEPTED, $stored->outcome);

    $dump = $this->dumpTables($settings);
    self::assertStringNotContainsString(self::MARKER, $dump);
    self::assertStringNotContainsString(self::MARKER, \implode("\n", $this->logs));
    self::assertStringNotContainsString(self::MARKER, \print_r([$accepted, $unknown], true));
    // The same scan finds an ordinary stored body, so it is not vacuous.
    self::assertStringContainsString(self::STORED_MARKER, $dump);

    $rows = $connection->fetchAll('SELECT `message`, `content_withheld_at`, `content_expires_at`, `status` FROM `sms` ORDER BY `id`');
    self::assertIsArray($rows);
    self::assertCount(3, $rows);
    foreach ([0, 1] as $index) {
      self::assertSame('', (string) $rows[$index]['message']);
      self::assertNotNull($rows[$index]['content_withheld_at']);
      self::assertNotNull($rows[$index]['content_expires_at']);
    }
    self::assertSame('delivered', (string) $rows[0]['status']);
    self::assertSame('unknown', (string) $rows[1]['status']);
    self::assertNull($rows[2]['content_withheld_at']);
  }

  #[DataProvider('drivers')]
  public function testReplayAndConflictMatrixOnTheDatabase(string $databaseDriver): void
  {
    $settings = $this->settings();
    $this->installFresh($settings);
    $connection = $this->connection($settings, $databaseDriver);
    $driver = new RecordingWithheldDriver();
    $service = $this->service($connection, $settings['database'], $driver);

    self::assertSame(SendResult::ACCEPTED, $service->send($this->withheld('one'))->outcome);
    self::assertSame(SendResult::REPLAYED, $service->send($this->withheld('one'))->outcome);

    $conflicts = [
      'receiver' => [...$this->withheld('one'), 'receiver' => '+12025550171'],
      'sender' => [...$this->withheld('one'), 'sender' => 'OTHER'],
      'stored' => [...$this->withheld('one'), 'store_content' => true],
    ];
    foreach ($conflicts as $label => $request) {
      $result = $service->send($request);
      self::assertSame(SendResult::REJECTED, $result->outcome, $label);
      self::assertArrayHasKey(ErrorCode::IDEMPOTENCY_CONFLICT, $result->errors, $label);
    }

    $driver->sendResult = new ProviderSendResult('fake', 'REF-S2', 'TEST', '0.10000000', 'USD');
    $storedKey = ['receiver' => '+12025550170', 'message' => 'stored', 'idempotency_key' => 'stored-first'];
    self::assertSame(SendResult::ACCEPTED, $service->send($storedKey)->outcome);
    $withheldOnStored = $service->send([...$storedKey, 'store_content' => false]);
    self::assertArrayHasKey(ErrorCode::IDEMPOTENCY_CONFLICT, $withheldOnStored->errors);

    self::assertSame(2, $driver->sendCount);
    $count = $connection->fetchOne('SELECT COUNT(*) AS `count` FROM `sms`');
    self::assertIsArray($count);
    self::assertSame('2', (string) $count['count']);
  }

  public function testMigrationAppliesVerifiesAndRollsBackOnAV110SchemaWithData(): void
  {
    $settings = $this->settings();
    $mysqli = $this->mysqli($settings);
    $this->runSql($mysqli, 'DROP TABLE IF EXISTS `sms_delivery_event`; DROP TABLE IF EXISTS `sms`; ' . $this->schemaFile(__DIR__ . '/Fixtures/install-1.1.0.sql'));
    $v110Columns = $this->columns($mysqli);
    $v110Indexes = $this->indexes($mysqli);

    // v1.2 code sends stored content on an unmigrated v1.1.0 schema, and fails
    // closed on a withheld request because the column does not exist yet.
    $connection = $this->connection($settings, 'mysqli');
    $driver = new RecordingWithheldDriver();
    $service = $this->service($connection, $settings['database'], $driver);
    foreach (['a', 'b', 'c'] as $suffix) {
      $driver->sendResult = new ProviderSendResult('fake', 'REF-M-' . $suffix, 'TEST', '0.10000000', 'USD');
      $result = $service->send(['receiver' => '+12025550170', 'message' => 'before ' . $suffix, 'idempotency_key' => 'm-' . $suffix]);
      self::assertSame(SendResult::ACCEPTED, $result->outcome);
    }
    $unmigrated = $service->send($this->withheld('unmigrated'));
    self::assertSame(SendResult::INFRASTRUCTURE_FAILED, $unmigrated->outcome);
    self::assertSame(3, $driver->sendCount);
    $checksum = $this->dataChecksum($mysqli);

    $preflight = $this->runSqlFile($mysqli, 'sql/migrations/1.2.0-preflight.sql');
    self::assertSame([], $preflight[0], 'v1.1.0 columns are present');
    self::assertSame([], $preflight[1], 'the 1.2.0 column is not yet present');
    self::assertSame('3', (string) $preflight[2][0]['sms_rows']);

    $this->runSqlFile($mysqli, 'sql/migrations/1.2.0.sql');
    $this->runSqlFile($mysqli, 'sql/migrations/1.2.0.sql');
    $verify = $this->runSqlFile($mysqli, 'sql/migrations/1.2.0-verify.sql');
    self::assertSame('0', (string) $verify[0][0]['missing_content_withheld_at']);
    self::assertSame('0', (string) $verify[1][0]['content_withheld_at_shape_mismatch']);
    self::assertSame('0', (string) $verify[2][0]['withheld_rows_with_stored_message']);
    self::assertSame($checksum, $this->dataChecksum($mysqli), 'existing rows are unchanged');
    $nulls = $mysqli->query('SELECT COUNT(*) AS `count` FROM `sms` WHERE `content_withheld_at` IS NOT NULL');
    self::assertInstanceOf(\mysqli_result::class, $nulls);
    self::assertSame('0', (string) ($nulls->fetch_assoc()['count'] ?? ''));
    $migratedColumns = $this->columns($mysqli);
    $migratedIndexes = $this->indexes($mysqli);

    // A replay of a pre-migration stored row still replays after migration.
    $replay = $service->send(['receiver' => '+12025550170', 'message' => 'before a', 'idempotency_key' => 'm-a']);
    self::assertSame(SendResult::REPLAYED, $replay->outcome);
    $driver->sendResult = new ProviderSendResult('fake', 'REF-M-W', 'TEST', '0.10000000', 'USD');
    self::assertSame(SendResult::ACCEPTED, $service->send($this->withheld('migrated'))->outcome);

    $rollback = $this->runSqlFile($mysqli, 'sql/migrations/1.2.0-rollback.sql');
    self::assertSame([['status' => 'sent', 'withheld_rows' => '1']], $this->stringRows($rollback[0]));
    self::assertSame([], $rollback[1], 'no unresolved withheld rows');
    self::assertSame($v110Columns, $this->columns($mysqli), 'rollback restores the v1.1.0 columns');
    self::assertSame($v110Indexes, $this->indexes($mysqli));
    $remaining = $mysqli->query('SELECT COUNT(*) AS `count` FROM `sms`');
    self::assertInstanceOf(\mysqli_result::class, $remaining);
    self::assertSame('4', (string) ($remaining->fetch_assoc()['count'] ?? ''));
    $rerun = $this->runSqlFile($mysqli, 'sql/migrations/1.2.0-rollback.sql');
    self::assertSame([], $rerun[0], 'a rerun rollback reports nothing');
    self::assertSame([], $rerun[1]);
    self::assertSame($v110Columns, $this->columns($mysqli));
    $missing = $this->runSqlFile($mysqli, 'sql/migrations/1.2.0-verify.sql');
    self::assertSame('1', (string) $missing[0][0]['missing_content_withheld_at'], 'verify reports a missing column');

    // A fresh v1.2 install is column- and index-identical to the migrated schema.
    $this->runSql($mysqli, 'DROP TABLE IF EXISTS `sms_delivery_event`; DROP TABLE IF EXISTS `sms`; ' . $this->schemaFile(__DIR__ . '/../../sql/install.sql'));
    self::assertSame($migratedColumns, $this->columns($mysqli));
    self::assertSame($migratedIndexes, $this->indexes($mysqli));
    $mysqli->close();
  }

  /** @return iterable<string, array{string}> */
  public static function drivers(): iterable
  {
    yield 'MySQLi' => ['mysqli'];
    yield 'PDO MySQL' => ['pdo'];
  }

  /** @return array<string, mixed> */
  private function withheld(string $suffix): array
  {
    return [
      'receiver' => '+12025550170', 'message' => 'Code ' . self::MARKER . ' ' . $suffix,
      'idempotency_key' => 'withheld-' . $suffix, 'store_content' => false,
    ];
  }

  private function service(SQLDatabase $connection, string $database, RecordingWithheldDriver $driver, ?int $retentionDays = null): SmsService
  {
    $options = [
      'db_name' => $database, 'default_driver' => 'fake', 'default_sender' => 'TEST',
      'logger' => function (string $code, \Throwable $exception, array $context = []): void {
        $rendered = $code . \json_encode($context, JSON_THROW_ON_ERROR) . (string) $exception;
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
          $rendered .= $current->getMessage() . \print_r($current->getTrace(), true);
        }
        $this->logs[] = $rendered;
      },
      'drivers' => ['fake' => ['driver' => $driver, 'default_sender' => 'TEST', 'allowed_senders' => ['TEST', 'OTHER']]],
    ];
    if ($retentionDays !== null) $options['content_retention_days'] = $retentionDays;
    return new SmsService($connection, SmsConfig::fromArray($options));
  }

  /** @param array{host: string, port: int, database: string, user: string, password: string} $settings */
  private function dumpTables(array $settings): string
  {
    $mysqli = $this->mysqli($settings);
    $dump = '';
    foreach (['sms', 'sms_delivery_event'] as $table) {
      $result = $mysqli->query("SELECT * FROM `{$table}`");
      self::assertInstanceOf(\mysqli_result::class, $result);
      while ($row = $result->fetch_assoc()) {
        foreach ($row as $column => $value) {
          $dump .= "{$table}.{$column}=" . ($value === null ? 'NULL' : (string) $value) . "\n";
        }
      }
    }
    $mysqli->close();
    return $dump;
  }

  /** @return list<array<string, string|null>> */
  private function columns(\mysqli $mysqli): array
  {
    return $this->query($mysqli, "SELECT `COLUMN_NAME`, `ORDINAL_POSITION`, `COLUMN_DEFAULT`, `IS_NULLABLE`, `COLUMN_TYPE`, `CHARACTER_SET_NAME`, `COLLATION_NAME`, `EXTRA` FROM information_schema.COLUMNS WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` IN ('sms', 'sms_delivery_event') ORDER BY `TABLE_NAME`, `ORDINAL_POSITION`");
  }

  /** @return list<array<string, string|null>> */
  private function indexes(\mysqli $mysqli): array
  {
    return $this->query($mysqli, "SELECT `TABLE_NAME`, `INDEX_NAME`, `SEQ_IN_INDEX`, `COLUMN_NAME`, `NON_UNIQUE` FROM information_schema.STATISTICS WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` IN ('sms', 'sms_delivery_event') ORDER BY `TABLE_NAME`, `INDEX_NAME`, `SEQ_IN_INDEX`");
  }

  private function dataChecksum(\mysqli $mysqli): string
  {
    $rows = $this->query($mysqli, 'SELECT `id`, `code`, `status`, `provider`, `idempotency_scope`, HEX(`idempotency_key_hash`) AS `key_hash`, `version`, `sender`, `receiver`, `message`, `fees`, `reference`, `meta`, `content_expires_at`, `content_redacted_at` FROM `sms` ORDER BY `id`');
    return \hash('sha256', \serialize($rows));
  }

  /** @return list<array<string, string|null>> */
  private function query(\mysqli $mysqli, string $sql): array
  {
    $result = $mysqli->query($sql);
    self::assertInstanceOf(\mysqli_result::class, $result, $mysqli->error);
    return $this->stringRows($result->fetch_all(MYSQLI_ASSOC));
  }

  /**
   * @param list<array<string, mixed>> $rows
   * @return list<array<string, string|null>>
   */
  private function stringRows(array $rows): array
  {
    return \array_map(
      static fn(array $row): array => \array_map(static fn(mixed $value): ?string => $value === null ? null : (string) $value, $row),
      $rows,
    );
  }

  /** @return list<list<array<string, mixed>>> one entry per result set */
  private function runSqlFile(\mysqli $mysqli, string $relativePath): array
  {
    $sql = (string) \file_get_contents(__DIR__ . '/../../' . $relativePath);
    return $this->runSql($mysqli, $sql);
  }

  /** @return list<list<array<string, mixed>>> */
  private function runSql(\mysqli $mysqli, string $sql): array
  {
    $sets = [];
    if (!$mysqli->multi_query($sql)) self::fail($mysqli->error);
    do {
      $result = $mysqli->store_result();
      if ($result instanceof \mysqli_result) {
        $sets[] = $result->fetch_all(MYSQLI_ASSOC);
        $result->free();
      } elseif ($mysqli->errno !== 0) {
        self::fail($mysqli->error);
      }
    } while ($mysqli->more_results() && $mysqli->next_result());
    if ($mysqli->errno !== 0) self::fail($mysqli->error);
    return $sets;
  }

  private function schemaFile(string $path): string
  {
    return \rtrim(\trim((string) \file_get_contents($path)), ';');
  }

  /** @param array{host: string, port: int, database: string, user: string, password: string} $settings */
  private function installFresh(array $settings): void
  {
    $mysqli = $this->mysqli($settings);
    $this->runSql($mysqli, 'DROP TABLE IF EXISTS `sms_delivery_event`; DROP TABLE IF EXISTS `sms`; ' . $this->schemaFile(__DIR__ . '/../../sql/install.sql'));
    $mysqli->close();
  }

  /** @param array{host: string, port: int, database: string, user: string, password: string} $settings */
  private function mysqli(array $settings): \mysqli
  {
    return new \mysqli($settings['host'], $settings['user'], $settings['password'], $settings['database'], $settings['port']);
  }

  /** @param array{host: string, port: int, database: string, user: string, password: string} $settings */
  private function connection(array $settings, string $databaseDriver): SQLDatabase
  {
    return $databaseDriver === 'mysqli'
      ? new SQLDatabase($settings['host'], $settings['user'], $settings['password'], $settings['database'], true, (string) $settings['port'])
      : SQLDatabase::pdo('mysql', $settings['host'], $settings['port'], $settings['database'], $settings['user'], $settings['password']);
  }

  /** @return array{host: string, port: int, database: string, user: string, password: string} */
  private function settings(): array
  {
    $database = \getenv('SMS_TEST_DATABASE');
    if (!\is_string($database) || !\str_ends_with($database, '_test')) {
      self::markTestSkipped('Set SMS_TEST_DATABASE to a disposable database ending in _test to run SQL integration tests.');
    }
    return [
      'host' => \getenv('SMS_TEST_HOST') ?: '127.0.0.1',
      'port' => (int) (\getenv('SMS_TEST_PORT') ?: 3306),
      'database' => $database,
      'user' => \getenv('SMS_TEST_USER') ?: '',
      'password' => \getenv('SMS_TEST_PASSWORD') ?: '',
    ];
  }
}
