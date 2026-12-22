<?php

declare(strict_types=1);

use App\Support\NumeroEnLetras;

it('🔴 escribe los veintes enteros en mayusculas y con su acento', function (string $monto, string $letras): void {
    expect(NumeroEnLetras::lempiras($monto))->toBe($letras);
})->with([
    ['1122.00', 'MIL CIENTO VEINTIDÓS CON 00/100 LEMPIRAS'],
    ['21.00', 'VEINTIUNO CON 00/100 LEMPIRAS'],
    ['3723.61', 'TRES MIL SETECIENTOS VEINTITRÉS CON 61/100 LEMPIRAS'],
    ['26000.00', 'VEINTISÉIS MIL CON 00/100 LEMPIRAS'],
    ['2282.50', 'DOS MIL DOSCIENTOS OCHENTA Y DOS CON 50/100 LEMPIRAS'],
]);

it('🔴 ningun monto sale con minusculas', function (): void {
    foreach ([...range(0, 1100), 21021, 22022, 121129, 1022022] as $monto) {
        $letras = NumeroEnLetras::lempiras((string) $monto);

        expect($letras)->toBe(mb_strtoupper($letras));
    }
});
