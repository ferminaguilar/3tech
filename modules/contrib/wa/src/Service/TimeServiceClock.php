<?php

namespace Drupal\wa\Service;

use Drupal\Component\Datetime\TimeInterface;
use Psr\Clock\ClockInterface;

/**
 * Presents Drupal's time service as a PSR-20 clock.
 *
 * The WebAuthn library reads the time through this interface. Handing it
 * Drupal's time service keeps every validity check of a ceremony on one clock.
 */
class TimeServiceClock implements ClockInterface {

  /**
   * Constructs the clock.
   *
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   */
  public function __construct(protected TimeInterface $time) {}

  /**
   * {@inheritdoc}
   */
  public function now(): \DateTimeImmutable {
    return new \DateTimeImmutable('@' . $this->time->getCurrentTime());
  }

}
