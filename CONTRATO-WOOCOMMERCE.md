# Contrato de Cuando Quieras para WooCommerce

## Endpoints existentes, verificados en NestJS

| Ruta | Autenticación y contrato |
| --- | --- |
| **POST /api/v1/integrations/woocommerce/pairing-codes** | Cookie Better Auth, origen confiable y X-Merchant-Id si corresponde. Sin cuerpo. 201 con data.code y data.expiresAt. El código es base64url de 43 caracteres y vence en diez minutos. |
| **POST /api/v1/integrations/woocommerce/pair** | Recibe **{"code":"..."}**. 201 con data.storeId y data.storeToken, en respuesta WOOCOMMERCE_STORE_LINKED. Consume el código de manera atómica y rota el token al volver a vincular. |
| **POST /api/v1/integrations/woocommerce/orders** | Encabezado **X-WooCommerce-Store-Token**. Para el pedido #14 el único cuerpo válido es **{"externalOrderId":"14"}**. 201 WOOCOMMERCE_ORDER_IMPORTED o 200 WOOCOMMERCE_ORDER_RETRIEVED en el reenvío. data.id contiene el ID ord_… y data.externalReference contiene el ID de WooCommerce. |
| **GET /api/v1/orders** y **GET /api/v1/orders/{id}** | Rutas comerciales con sesión. El listado admite source=wordpress y externalReference exacta. El detalle incluye checkoutSessionId, checkoutExpiresAt, paidAt, paidPaymentRequestId y latestPaymentAttempt. |
| **POST /api/v1/checkout/session/{id}/confirm** | Sesión comercial, permiso de cobro e Idempotency-Key. Para Push envía **{"paymentMethod":"CODI_PUSH","phoneNumber":"..."}**. En pedidos importados, NestJS vuelve a leer WooCommerce antes de reservar el intento. |
| **POST /api/v1/webhooks/pey** | Recibe la confirmación firmada de pey. Concilia en NestJS y actualiza el pedido a PAID. |

NestJS determina el comercio y la tienda a partir del token. Consulta **GET /wp-json/wc/v3/orders/{id}** por HTTPS con una clave REST de lectura. Acepta MXN, importe positivo y un pedido en pending u on-hold sin fecha de pago. Devuelve 422 si al importar llegan campos adicionales, incluido amount. El reenvío conserva el mismo pedido mientras siga elegible y mantenga el total. Si este cambia, devuelve 409 WOOCOMMERCE_ORDER_CHANGED. El vínculo es único por tienda e ID externo y se guarda en la transacción del pedido y su checkout.

Al solicitar el Push, un cambio de total, un pedido ya pagado o una lectura fallida bloquean el intento. El backend ya protege las repeticiones de un intento existente. El teléfono se solicita o confirma al cobrar en el dashboard. La importación no lo transmite. El checkout actual vence a los 30 minutos. Para permitir cobrar pedidos importados que llevan más tiempo pendientes, NestJS debe acordar cómo renovar o diferir el checkout sin crear otro pedido ni habilitar un segundo intento incierto.

Código revisado en C:\proyectos\demo: docs/woocommerce-import.md, src/integrations/woocommerce/woocommerce.controller.ts, woocommerce.service.ts y woocommerce-client.ts, migrations/007-woocommerce-import.sql y test/integration/orders/woocommerce.integration.ts. En C:\proyectos\cuando_quieras se revisaron src/features/orders/DetailPage.tsx, order-schema.ts y src/features/charges/charge-mutation.ts.

## Dependencias de NestJS para el alta autónoma

El backend actual usa WOOCOMMERCE_URL, WOOCOMMERCE_MERCHANT_ID, WOOCOMMERCE_CONSUMER_KEY y WOOCOMMERCE_CONSUMER_SECRET de una sola tienda. El canje devuelve storeId y storeToken. Para trasladar la autorización al vendedor desde WooCommerce:

1. Crear un intento de autorización para la tienda y el comercio autenticado. Generar un estado de un solo uso que se vincule al comercio, al sitio HTTPS esperado y al intento pendiente. WooCommerce admite ese valor opaco en su parámetro **user_id**, que pertenece a la aplicación.
2. Abrir **/wc-auth/v1/authorize** del sitio con **app_name=Cuando Quieras**, **scope=read**, **user_id**, **return_url** y **callback_url**. El vendedor aprueba en WooCommerce. [Autenticación oficial de WooCommerce](https://developer.woocommerce.com/docs/apis/rest-api/authentication/).
3. Implementar el callback HTTPS accesible desde WordPress. WooCommerce envía key_id, user_id, consumer_key, consumer_secret y key_permissions por POST al servidor. Validar el intento, verificar el permiso de lectura, probar la clave contra la tienda esperada y almacenarla de manera segura por storeId. La URL de retorno solo informa la finalización tras confirmar el callback en el backend.
4. Seleccionar las credenciales de la tienda vinculada en cada importación y prevalidación de cobro. Añadir rotación o revocación. El canje del plugin puede seguir usando el código breve mientras se implementa la redirección de vuelta a WP Admin.

El ZIP implementa el canje por código y guarda el token en una opción del servidor WordPress que no se carga automáticamente. El vendedor trabaja desde una sola pantalla. Para la prueba local se aprovisionó una clave revocable de lectura con la etiqueta **Cuando Quieras demo local** en WooCommerce. Se entregó solo al proceso de NestJS de prueba. La clave y los secretos de pey quedan fuera del plugin y del proyecto.

## Contrato propuesto para sincronizar pagos

El siguiente receptor está implementado en el ZIP. El emisor y la entrega del secreto siguen pendientes en NestJS.

- **POST /wp-json/cuando-quieras/v1/payments** en la tienda vinculada. NestJS guarda un evento order.paid en su tabla de salida dentro de la transacción que cambia el pedido a PAID. Publica después del commit y conserva el mismo ID de evento durante reintentos.
- Entregar **paymentWebhookSecret** al plugin como campo adicional de data en el canje. Usar un secreto por tienda con el prefijo whsec_ seguido por 32 bytes aleatorios en base64 estándar. Este secreto debe ser independiente del token de importación y del webhook de pey. La ruta responde 503 mientras la tienda carezca del secreto.
- Usar **webhook-id** alfanumérico con guion o subrayado, de hasta 128 caracteres, **webhook-timestamp** en segundos Unix y **webhook-signature** con v1 y HMAC-SHA256, siguiendo [Standard Webhooks](https://github.com/standard-webhooks/standard-webhooks/blob/main/spec/standard-webhooks.md). El servidor firma el cuerpo JSON original. El receptor exige una diferencia máxima de cinco minutos, por lo que se vuelve a firmar con timestamp actualizado en cada entrega.
- Registrar el destino desde la tienda autorizada y entregar sobre HTTPS. El NestJS de prueba debe poder resolver y alcanzar tienda-demo.local usando su certificado. Una instancia externa requiere conectividad explícita a WordPress.

Ejemplo de cuerpo para un entorno simulado:

~~~json
{
  "type": "order.paid",
  "storeId": "aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa",
  "externalOrderId": "14",
  "orderId": "ord_bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb",
  "paymentRequestId": "cccccccc-cccc-4ccc-8ccc-cccccccccccc",
  "amount": 1,
  "currency": "MXN",
  "paidAt": "2026-12-11T19:30:00.000Z"
}
~~~

WordPress verifica la firma y coteja la tienda, el ID externo, el ID interno y el total vigente. Usa un bloqueo por pedido y el paymentRequestId como referencia de transacción. El primer pago válido responde 200 applied y una repetición responde 200 already_applied. Firma inválida devuelve 401, tienda incorrecta 403, pedido inexistente 404, vínculo o total incompatible 409. Una operación ocupada o un guardado fallido devuelve 503 para reintentar. Los errores de validación y los conflictos de negocio se registran para revisión en NestJS. El receptor usa payment_complete() de WooCommerce y nunca envía una solicitud de cobro.

## Dependencias del dashboard React

- Añadir **Conectar WooCommerce** para iniciar la autorización y mostrar el código de diez minutos mientras siga disponible ese flujo. Mostrar estados de autorización pendiente, caducada, rechazada o completada.
- Mantener el filtro de origen WordPress y el enlace al listado de pedidos del comercio. En el detalle importar checkoutSessionId y checkoutExpiresAt en el esquema de respuesta y mostrar **Cobrar con CoDi** sobre el pedido existente. Pedir o confirmar el teléfono autorizado y reutilizar el endpoint de checkout. Preservar la misma clave idempotente ante un resultado incierto, consultar el intento antes de volver a enviar y mostrar los conflictos de WooCommerce.
- Cuando exista el emisor de order.paid, mostrar el estado de sincronización con WooCommerce si el backend lo incluye. El estado comercial PAID y la entrega a WordPress son operaciones distintas.

## Verificación sin dinero

La instalación desde el ZIP, la vinculación real y el reenvío del #14 dejaron un único pedido de 1 centavo en MXN en NestJS. En pruebas independientes dentro de WordPress, un pedido temporal conservó su estado En espera tras firma inválida, timestamp vencido o importe distinto. La prueba también rechazó tienda, ID interno y moneda incorrectos. El evento válido repetido registró una única vez el pago y una única ejecución del hook de pago. El **#14** se dejó En espera. Está pendiente conectar un evento real de NestJS a WordPress cuando exista el emisor.
