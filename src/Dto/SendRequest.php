<?php

declare(strict_types=1);

namespace TimeFrontiers\Sms\Dto;

use TimeFrontiers\Phone;
use TimeFrontiers\Sms\Config\SmsConfig;
use TimeFrontiers\Sms\Encoding\SegmentCounter;
use TimeFrontiers\Sms\Exception\SendValidationException;
use TimeFrontiers\Validation\Validator;

final readonly class SendRequest
{
  /**
   * Reader for a withheld body. Null for an ordinary (stored-content) request,
   * whose body is the public $message.
   *
   * @var (\Closure(): string)|null
   */
  private ?\Closure $withheldMessageReader;

  /**
   * For a withheld request, $message is the empty string and the body is held
   * only by the private reader.
   */
  private function __construct(
    public string $receiver,
    public string $message,
    public ?string $requestedSender,
    public ?string $requestedDriver,
    public string $user,
    public ?string $batch,
    public ?int $messageId,
    public string $direction,
    public string $idempotencyScope,
    public string $idempotencyKeyHash,
    public int $messageSegments,
    public string $messageEncoding,
    public bool $storeContent = true,
    #[\SensitiveParameter] ?string $withheldMessage = null,
  ) {
    if ($storeContent !== ($withheldMessage === null) || (!$storeContent && $message !== '')) {
      throw new \LogicException('A withheld SMS request must carry its body only through the private reader.');
    }
    $this->withheldMessageReader = $withheldMessage === null
      ? null
      : static fn(): string => $withheldMessage;
  }

  /** @param array<string, mixed> $data */
  public static function fromArray(#[\SensitiveParameter] array $data, SmsConfig $config): self
  {
    $errors = [];

    $receiver = self::string($data, 'receiver', 32, $errors, required: true);
    $message = self::string($data, 'message', null, $errors, required: true, trim: false);
    $sender = self::string($data, 'sender', 16, $errors);
    $driver = self::string($data, 'driver', 32, $errors);
    $user = self::string($data, 'user', 15, $errors) ?? 'SYSTEM';
    $batch = self::string($data, 'batch', 15, $errors);
    $direction = self::string($data, 'direction', 16, $errors) ?? 'outbound';
    $scope = self::string($data, 'idempotency_scope', 64, $errors) ?? $config->idempotencyScope;
    $idempotencyKey = self::string($data, 'idempotency_key', 128, $errors);

    $storeContent = $data['store_content'] ?? true;
    if (!\is_bool($storeContent)) {
      $errors['store_content'][] = 'Must be a boolean.';
      $storeContent = true;
    }
    if (!$storeContent && $idempotencyKey === null && !isset($errors['idempotency_key'])) {
      // A withheld row cannot be matched by content on replay, so only a
      // caller-supplied key can make a retry safe.
      $errors['idempotency_key'][] = 'Is required when store_content is false.';
    }

    $messageId = $data['message_id'] ?? null;
    if ($messageId !== null && (!\is_int($messageId) || $messageId < 1)) {
      $errors['message_id'][] = 'Must be a positive integer or null.';
      $messageId = null;
    }

    if ($direction !== 'outbound') {
      $errors['direction'][] = 'Sms::send() accepts outbound messages only.';
    }

    if (!\preg_match('/^[A-Za-z0-9_.:-]+$/D', $scope)) {
      $errors['idempotency_scope'][] = 'Contains unsupported characters.';
    }

    $normalizedReceiver = null;
    if ($receiver !== null) {
      $normalizedReceiver = Phone::toE164($receiver, $config->defaultRegion);
      if ($normalizedReceiver === null) {
        $errors['receiver'][] = 'Could not be normalized to a valid E.164 number.';
      } else {
        $validation = Validator::make(['receiver' => $normalizedReceiver], ['receiver' => 'required|phone']);
        if ($validation->fails()) {
          $errors['receiver'] = \array_merge($errors['receiver'] ?? [], $validation->errorsFor('receiver'));
        } else {
          $normalizedReceiver = (string) $validation->get('receiver');
        }
      }
    }

    $segmentCount = null;
    if ($message !== null) {
      if (\trim($message) === '') {
        $errors['message'][] = 'Must not be empty.';
      } else {
        try {
          $segmentCount = (new SegmentCounter())->count($message);
          if ($segmentCount->segments > $config->maxSegments) {
            $errors['message'][] = "Exceeds the configured {$config->maxSegments}-segment transport limit.";
          }
        } catch (\InvalidArgumentException $exception) {
          $errors['message'][] = $exception->getMessage();
        }
      }
    }

    if ($errors !== []) {
      throw new SendValidationException($errors);
    }

    if ($idempotencyKey === null) {
      $idempotencyKey = \bin2hex(\random_bytes(32));
    }

    if ($normalizedReceiver === null || $message === null || $segmentCount === null) {
      throw new \LogicException('Validated SMS input is incomplete.');
    }

    return new self(
      $normalizedReceiver,
      $storeContent ? $segmentCount->message : '',
      $sender,
      $driver,
      $user,
      $batch,
      $messageId,
      $direction,
      $scope,
      \hash('sha256', $idempotencyKey, true),
      $segmentCount->segments,
      $segmentCount->encoding,
      $storeContent,
      $storeContent ? null : $segmentCount->message,
    );
  }

  /**
   * The exact normalized body to hand to the provider. For a stored-content
   * request this is $message; for a withheld request it is read from the
   * private reader and is never a property value.
   */
  public function transportMessage(): string
  {
    return $this->withheldMessageReader === null
      ? $this->message
      : ($this->withheldMessageReader)();
  }

  /** @return array<string, mixed> */
  public function __debugInfo(): array
  {
    return [
      'receiver' => $this->receiver,
      'message' => $this->storeContent ? $this->message : '[WITHHELD]',
      'requestedSender' => $this->requestedSender,
      'requestedDriver' => $this->requestedDriver,
      'user' => $this->user,
      'batch' => $this->batch,
      'messageId' => $this->messageId,
      'direction' => $this->direction,
      'idempotencyScope' => $this->idempotencyScope,
      'idempotencyKeyHash' => \bin2hex($this->idempotencyKeyHash),
      'messageSegments' => $this->messageSegments,
      'messageEncoding' => $this->messageEncoding,
      'storeContent' => $this->storeContent,
    ];
  }

  /**
   * A stored-content request serializes its public fields. A withheld request
   * refuses, so its body can never reach a serialized payload.
   *
   * @return array<string, mixed>
   */
  public function __serialize(): array
  {
    if (!$this->storeContent) {
      throw new \LogicException('A withheld-content SMS request cannot be serialized.');
    }
    return [
      'receiver' => $this->receiver,
      'message' => $this->message,
      'requestedSender' => $this->requestedSender,
      'requestedDriver' => $this->requestedDriver,
      'user' => $this->user,
      'batch' => $this->batch,
      'messageId' => $this->messageId,
      'direction' => $this->direction,
      'idempotencyScope' => $this->idempotencyScope,
      'idempotencyKeyHash' => $this->idempotencyKeyHash,
      'messageSegments' => $this->messageSegments,
      'messageEncoding' => $this->messageEncoding,
    ];
  }

  /** @param array<string, mixed> $data */
  public function __unserialize(array $data): void
  {
    $this->receiver = self::serializedString($data, 'receiver');
    $this->message = self::serializedString($data, 'message');
    $this->requestedSender = self::serializedNullableString($data, 'requestedSender');
    $this->requestedDriver = self::serializedNullableString($data, 'requestedDriver');
    $this->user = self::serializedString($data, 'user');
    $this->batch = self::serializedNullableString($data, 'batch');
    $messageId = $data['messageId'] ?? null;
    if ($messageId !== null && !\is_int($messageId)) {
      throw new \UnexpectedValueException('Serialized SMS request is invalid.');
    }
    $this->messageId = $messageId;
    $this->direction = self::serializedString($data, 'direction');
    $this->idempotencyScope = self::serializedString($data, 'idempotencyScope');
    $this->idempotencyKeyHash = self::serializedString($data, 'idempotencyKeyHash');
    $segments = $data['messageSegments'] ?? null;
    if (!\is_int($segments)) {
      throw new \UnexpectedValueException('Serialized SMS request is invalid.');
    }
    $this->messageSegments = $segments;
    $this->messageEncoding = self::serializedString($data, 'messageEncoding');
    $this->storeContent = true;
    $this->withheldMessageReader = null;
  }

  /** @param array<string, mixed> $data */
  private static function serializedString(array $data, string $key): string
  {
    $value = $data[$key] ?? null;
    if (!\is_string($value)) {
      throw new \UnexpectedValueException('Serialized SMS request is invalid.');
    }
    return $value;
  }

  /** @param array<string, mixed> $data */
  private static function serializedNullableString(array $data, string $key): ?string
  {
    $value = $data[$key] ?? null;
    if ($value !== null && !\is_string($value)) {
      throw new \UnexpectedValueException('Serialized SMS request is invalid.');
    }
    return $value;
  }

  /**
   * @param array<string, mixed> $data
   * @param array<string, list<string>> $errors
   */
  private static function string(
    #[\SensitiveParameter] array $data,
    string $field,
    ?int $max,
    array &$errors,
    bool $required = false,
    bool $trim = true,
  ): ?string {
    $value = $data[$field] ?? null;
    if ($value === null) {
      if ($required) {
        $errors[$field][] = 'Is required.';
      }
      return null;
    }
    if (!\is_string($value)) {
      $errors[$field][] = 'Must be a string.';
      return null;
    }

    $value = $trim ? \trim($value) : $value;
    if ($value === '') {
      if ($required) {
        $errors[$field][] = 'Must not be empty.';
      }
      return null;
    }
    if ($max !== null && \mb_strlen($value, 'UTF-8') > $max) {
      $errors[$field][] = "Must not exceed {$max} characters.";
      return null;
    }
    return $value;
  }
}
