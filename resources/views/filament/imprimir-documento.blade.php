{{--
    IMPRIMIR SIN SALIR DE LA PANTALLA

    El ticket y el corte se cargan en un marco OCULTO que se manda a imprimir
    solo. La cajera no cambia de pestaña ni pierde el punto de venta: aparece
    el diálogo de impresión y, al cerrarlo, sigue exactamente donde estaba.

    Antes esto abría una pestaña nueva. Después de cada venta había que
    cerrarla y volver — decenas de veces al día, justo la fricción que §14
    manda eliminar.

    Va enganchado al BODY_END del panel para que cualquier pantalla pueda
    disparar la impresión con un solo evento, sin repetir esto en cada vista.
--}}
<div
    x-data
    x-on:imprimir-documento.window="
        /* El marco anterior se descarta: si la cajera reimprime tres veces
           seguidas, no deben quedar tres marcos colgando del DOM. */
        document.getElementById('marco-de-impresion')?.remove();

        const marco = document.createElement('iframe');
        marco.id = 'marco-de-impresion';
        marco.setAttribute('aria-hidden', 'true');
        marco.setAttribute('tabindex', '-1');

        /* Fuera de la vista pero RENDERIZADO. Con display:none el navegador no
           lo pinta y window.print() no imprime nada. */
        marco.style.cssText = 'position:fixed;left:-10000px;top:0;width:80mm;height:1px;border:0;';
        marco.src = $event.detail.url;

        document.body.appendChild(marco);
    "
></div>
