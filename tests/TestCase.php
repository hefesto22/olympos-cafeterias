<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Livewire\Livewire;

abstract class TestCase extends BaseTestCase
{
    /**
     * Livewire guarda en propiedades ESTÁTICAS si ya se dibujó un componente
     * "en este request" (5-dic-2026). Entre tests de un mismo proceso eso no se
     * limpia solo: el primer ticket que pedía el test siguiente salía con los
     * scripts de Livewire inyectados y el segundo no, y las pruebas que
     * comparan dos impresiones fallaban según el orden en que les tocaba
     * correr (solo en paralelo). Cada test arranca limpio.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Livewire::flushState();
    }
}
