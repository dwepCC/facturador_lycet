<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * La empresa ya está registrada con otro sistema (p. ej. Tukifac). Sigue siendo un error de datos
 * (400) para quien no sepa tratarla, pero los endpoints de alta la convierten en 409 para que el
 * sistema que llama pueda preguntar al usuario si quiere pedir el traspaso.
 */
class EmpresaDeOtroSistemaException extends EmpresaDatosInvalidosException
{
    private string $currentConsumer;

    public function __construct(string $ruc, string $currentConsumer)
    {
        parent::__construct($ruc, 'La empresa pertenece a otro sistema: no se puede modificar con este acceso.');
        $this->currentConsumer = $currentConsumer;
    }

    public function getCurrentConsumer(): string
    {
        return $this->currentConsumer;
    }
}
