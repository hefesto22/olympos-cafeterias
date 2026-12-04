{{--
    QR IMPRIMIBLE DEL MENÚ (§9.G.9)

    Se abre desde el panel y se manda a imprimir. Pensado para pegarse en la
    puerta, en la mesa o junto a la caja.

    Sin @vite a propósito: es una hoja para imprimir, no una página de la app.
    Los estilos van embebidos para que imprima igual aunque el CSS compilado
    no esté disponible, y para que `@media print` no pelee con Tailwind.
--}}
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>QR del {{ $catalogo }} — {{ $tienda->nombre }}</title>
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif;
            color: #1c1917;
            background: #f5f5f4;
            display: flex;
            min-height: 100vh;
            align-items: center;
            justify-content: center;
            padding: 2rem;
        }
        .tarjeta {
            background: #fff;
            border-radius: 1.5rem;
            padding: 3rem 2.5rem;
            text-align: center;
            max-width: 26rem;
            width: 100%;
            box-shadow: 0 10px 40px rgba(0,0,0,.08);
        }
        .tienda { font-size: 1.6rem; font-weight: 650; letter-spacing: -.02em; margin: 0; }
        .invita { margin: .35rem 0 1.75rem; font-size: 1rem; color: #57534e; }
        .qr { display: block; width: 100%; max-width: 20rem; margin: 0 auto; height: auto; }
        .url {
            margin-top: 1.75rem;
            font-size: .8rem;
            color: #78716c;
            word-break: break-all;
            line-height: 1.5;
        }
        .imprimir {
            margin-top: 2rem;
            display: inline-block;
            border: 0;
            border-radius: .6rem;
            background: #1c1917;
            color: #fff;
            padding: .85rem 1.75rem;
            font-size: 1rem;
            cursor: pointer;
        }

        /* Al imprimir: fuera el fondo, la sombra y el botón. Solo la tarjeta. */
        @media print {
            body { background: #fff; padding: 0; display: block; }
            .tarjeta { box-shadow: none; border-radius: 0; max-width: none; margin: 0 auto; padding-top: 4rem; }
            .imprimir { display: none; }
        }
    </style>
</head>
<body>
    <div class="tarjeta">
        <h1 class="tienda">{{ $tienda->nombre }}</h1>
        <p class="invita">Escaneá para ver el {{ $catalogo }}</p>

        {{-- SVG incrustado: vectorial, imprime nítido a cualquier tamaño. --}}
        <div class="qr">{!! $qr !!}</div>

        {{-- Respaldo en texto: si la cámara falla, el enlace se puede teclear. --}}
        <p class="url">{{ $url }}</p>

        <button type="button" class="imprimir" onclick="window.print()">Imprimir</button>
    </div>
</body>
</html>
