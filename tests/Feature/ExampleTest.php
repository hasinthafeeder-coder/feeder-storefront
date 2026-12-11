<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_home_does_not_expose_a_product_catalog(): void
    {
        $this->get('/')
            ->assertNotFound()
            ->assertSee('Product unavailable');
    }
}
