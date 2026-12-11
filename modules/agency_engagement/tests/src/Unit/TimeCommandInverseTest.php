<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_engagement\Unit;

use Drupal\agency_engagement\Migration\TimeCommandInverse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Native command receipts prove exact input digests and replayable results.
 */
#[CoversClass(TimeCommandInverse::class)]
#[Group('agency')]
final class TimeCommandInverseTest extends TestCase {

  /**
   * Matching retained rows prove; digest or result drift refuses.
   */
  public function testProveRequiresExactDigestAndResult(): void {
    $input = [9, 17, ['seconds' => 120], 'Correct duration'];
    $result = ['id' => 41, 'uuid' => '11111111-1111-4111-8111-111111111104', 'revision' => 1];
    $row = [
      'actor' => 4,
      'operation' => 'amendment_proposed',
      'retry_key' => 'amend-propose01',
      'digest' => TimeCommandInverse::digest($input),
      'result' => TimeCommandInverse::encodeResult($result)['encoded'],
    ];
    TimeCommandInverse::prove($row, 'amendment_proposed', 'amend-propose01', $input, $result);

    try {
      TimeCommandInverse::prove(
        $row,
        'amendment_proposed',
        'amend-propose01',
        [9, 18, ['seconds' => 120], 'Correct duration'],
        $result,
      );
      $this->fail('Changed command input must refuse inverse proof.');
    }
    catch (\UnexpectedValueException $error) {
      $this->assertSame('time_command_inverse_digest', $error->getMessage());
    }

    $mutated = $result;
    $mutated['revision'] = 2;
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('time_command_inverse_result');
    TimeCommandInverse::prove($row, 'amendment_proposed', 'amend-propose01', $input, $mutated);
  }

}
