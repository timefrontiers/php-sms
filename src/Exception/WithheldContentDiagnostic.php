<?php

declare(strict_types=1);

namespace TimeFrontiers\Sms\Exception;

/**
 * Body-free stand-in passed to the configured logger instead of the original
 * throwable while a withheld-content send is in progress.
 *
 * It names the original throwable classes and the stable error code only. It
 * carries no original message, no previous throwable, and an empty stack
 * trace, because a frame argument anywhere in the call stack may hold the
 * withheld body.
 */
final class WithheldContentDiagnostic extends \RuntimeException
{
  /** @var list<class-string<\Throwable>> */
  public readonly array $originalClasses;

  private function __construct(public readonly string $errorCode, \Throwable $original)
  {
    $classes = [];
    for ($current = $original; $current !== null && \count($classes) < 8; $current = $current->getPrevious()) {
      $classes[] = $current::class;
    }
    $this->originalClasses = $classes;

    parent::__construct(
      'SMS diagnostic for a withheld-content message; original detail is withheld. Classes: '
      . \implode(' < ', $classes) . '.',
    );

    // The trace is captured at construction and may include host frames whose
    // arguments carry the body. Clear it so no logger can render them.
    (new \ReflectionProperty(\Exception::class, 'trace'))->setValue($this, []);
  }

  public static function from(string $errorCode, \Throwable $original): self
  {
    return $original instanceof self ? $original : new self($errorCode, $original);
  }
}
