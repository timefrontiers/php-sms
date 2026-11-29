<?php

declare(strict_types=1);

namespace TimeFrontiers\Sms\Tests\Support;

use TimeFrontiers\Sms\Driver\SmsDriverInterface;
use TimeFrontiers\Sms\Driver\SupportsWithheldContent;
use TimeFrontiers\Sms\Dto\ParsedDeliveryReport;
use TimeFrontiers\Sms\Dto\ProviderSendResult;
use TimeFrontiers\Sms\Dto\WebhookRequest;
use TimeFrontiers\Sms\Sms;

/**
 * Recording double for withheld-content sends. It captures what the driver
 * saw during send(), and keeps the Sms so a test can prove the transient body
 * was dropped after the call.
 */
final class RecordingWithheldDriver implements SmsDriverInterface, SupportsWithheldContent
{
  public int $sendCount = 0;
  public bool $webhookValid = true;
  public ?\Throwable $sendException = null;
  public ProviderSendResult $sendResult;
  public ParsedDeliveryReport $deliveryReport;
  /** @var list<string> */
  public array $transportMessages = [];
  /** @var list<string> */
  public array $storedMessages = [];
  /** @var list<string|null> */
  public array $withheldAt = [];
  public ?Sms $lastSms = null;
  /** @var list<string> */
  public array $entityRenderings = [];

  public function __construct(private readonly string $provider = 'fake')
  {
    $this->sendResult = new ProviderSendResult($provider, 'REF-W1', 'TEST', '0.12500000', 'USD');
    $this->deliveryReport = new ParsedDeliveryReport($provider, 'REF-W1', 'delivered', 'EV-W1', ['provider_status' => 'delivered']);
  }

  public function send(Sms $sms): ProviderSendResult
  {
    ++$this->sendCount;
    $this->transportMessages[] = $sms->transportMessage();
    $this->storedMessages[] = $sms->message();
    $this->withheldAt[] = $sms->contentWithheldAt();
    $this->lastSms = $sms;
    // Every rendering of the entity while the transient body is attached.
    \ob_start();
    \var_dump($sms);
    $dump = (string) \ob_get_clean();
    try {
      $serialized = \serialize($sms);
    } catch (\Throwable $exception) {
      $serialized = $exception::class . ': ' . $exception->getMessage();
    }
    $this->entityRenderings[] = $dump
      . \print_r($sms, true)
      . \var_export($sms, true)
      . \print_r((array) $sms, true)
      . (string) \json_encode(\get_object_vars($sms))
      . $serialized;
    if ($this->sendException !== null) throw $this->sendException;
    return $this->sendResult;
  }

  public function verifyDeliveryReport(WebhookRequest $request): bool
  {
    return $this->webhookValid;
  }

  public function parseDeliveryReport(WebhookRequest $request): ParsedDeliveryReport
  {
    return $this->deliveryReport;
  }

  public function getProviderName(): string
  {
    return $this->provider;
  }
}
