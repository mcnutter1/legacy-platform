<?php

namespace Tests\Unit;

use App\Services\Tax\Deductions;
use PHPUnit\Framework\TestCase;

class DeductionCategoriesTest extends TestCase
{
    public function test_default_category_matches(): void
    {
        $this->assertSame('vehicle_registration', Deductions::bucketFor('Car Registration', []));
        $this->assertSame('vehicle_registration', Deductions::bucketFor('DMV', []));
        $this->assertNull(Deductions::bucketFor('Auto Maintenance', []));
        $this->assertNull(Deductions::bucketFor('Car Registration', ['car registration' => 'none']));
        $this->assertSame('itemized.personal_property_tax', Deductions::BUCKETS['vehicle_registration']['feeds']);
    }
}
