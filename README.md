# Cuando Quieras para WooCommerce

## Instalar y conectar

1. Descarga [cuando-quieras-woocommerce.zip](cuando-quieras-woocommerce.zip). En WP Admin, abre **Plugins → Añadir plugin → Subir plugin**. Instala y activa el ZIP. WooCommerce debe estar activo.
2. Abre **WooCommerce → Cuando Quieras** y pulsa **Conectar con Cuando Quieras**.
3. En el dashboard, elige el comercio y pulsa **Autorizar en WooCommerce**. Aprueba el acceso de lectura y volverás a **Integraciones**. El plugin completa el vínculo automáticamente.
4. Importa o reenvía un pedido existente desde la pantalla del plugin, o espera el primer pedido elegible. Así el dashboard comprueba que la tienda puede enviar pedidos. **Conectar con un código** queda disponible si el vendedor necesita usar el método manual.

El plugin exige WordPress 6.7 o superior, PHP 8.1 o superior y WooCommerce activo.

## Tienda local

En Local WP, selecciona **tienda-demo** y pulsa **Start site**. [Abrir tienda](https://tienda-demo.local/) · [WP Admin](https://tienda-demo.local/wp-admin/) · [Pantalla del conector](https://tienda-demo.local/wp-admin/admin.php?page=cuando-quieras-woocommerce).

Para repetir el checkout manual, publica un producto simple virtual a **0.01** con moneda **MXN** y dos decimales. Deja desactivados los impuestos para la demo. Usa **Transferencia bancaria directa** con datos bancarios vacíos, activa la opción para pedidos virtuales si aparece y nómbrala **Pago manual de prueba**. Agrega una unidad a la cesta, introduce datos de facturación ficticios y coloca el pedido con ese método. Comprueba en **WooCommerce → Pedidos** el estado **En espera** y el total de **$0.01 MXN**. Guarda las contraseñas fuera de este proyecto.

### Datos verificados

| Dato | Resultado |
| --- | --- |
| WooCommerce | 11.3.2 |
| Pedido de WooCommerce | [#14](https://tienda-demo.local/wp-admin/admin.php?page=wc-orders&action=edit&id=14) |
| Importe y estado | $0.01 MXN, En espera (on-hold) |
| Pedido en NestJS | ord_32f13739-d167-47e4-9e29-82b64e470d97, PENDING_PAYMENT |
| Reenvío | Las dos importaciones devolvieron el mismo ID. PostgreSQL registró un vínculo para el #14. |

La instancia de prueba escuchaba solo en **127.0.0.1:3014**, con emisión CoDi deshabilitada. Usó el código actual de NestJS, el PostgreSQL existente, la API REST de solo lectura de tienda-demo y el certificado de Local WP. Se dejó WooCommerce apuntando a ese puerto mediante la constante no secreta **CQWC_API_URL**. El backend que ya estaba en el puerto 3000 no publicaba las rutas WooCommerce en el momento de la verificación. Para reiniciar en una sesión posterior, el operador debe arrancar el backend actualizado con sus credenciales de lectura y apuntar la constante al puerto que use. Si cambia la dirección de la API, vuelve a conectar y reenvía el pedido para que el plugin compruebe el vínculo con el nuevo endpoint.

## Operación y verificación

- Direcciones de UniPay: por omisión el plugin usa producción (**https://api.cuandoquieras.club-ti.com** y **https://cuandoquieras.club-ti.com**), así que el comerciante no configura nada. Para desarrollo se pueden cambiar en **wp-config.php** con **CQWC_API_URL** (NestJS) y **CQWC_DASHBOARD_URL** (dashboard); fuera de un entorno local deben ser HTTPS. En **tienda-demo.local** o con `WP_ENVIRONMENT_TYPE=local`, los valores por omisión son **http://localhost:3000** y **http://localhost:5173**.
- Para emitir un código de demo desde el backend actualizado, llama a **POST /api/v1/integrations/woocommerce/pairing-codes** desde una sesión comercial autenticada en un origen confiable. El dashboard deberá ofrecer este paso desde su interfaz.
- Para actualizar el ZIP desde PowerShell, ejecuta **tar.exe -a -cf cuando-quieras-woocommerce.zip cuando-quieras-woocommerce** en este directorio.
- Para repetir las pruebas del receptor, ejecuta **wp eval-file** con la ruta absoluta de **tests/wordpress-integration.php** desde el Site Shell de Local. Usa pedidos temporales y respuestas de prueba. Comprueba que el pedido de prueba sigue en espera tras una firma inválida o un importe distinto y que un pago válido repetido solo ejecuta una vez la acción de pago de WooCommerce.
- [Contrato verificado y dependencias de NestJS y React](CONTRATO-WOOCOMMERCE.md).
