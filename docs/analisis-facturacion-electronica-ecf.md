# Análisis de Esfuerzo e Implementación: Comprobantes Fiscales Electrónicos (e-CF)
## Plataforma Cambialó RD (Web & Móvil)

---

## 1. Resumen Ejecutivo

En la República Dominicana, la facturación electrónica está regulada por la **Ley 32-23 de Facturación Electrónica** y las normativas de la **DGII** (Dirección General de Impuestos Internos). 

A diferencia de un recibo o factura interna en PDF, un **Comprobante Fiscal Electrónico (e-CF)** es un documento fiscal digital en formato **XML estructurado**, firmado digitalmente mediante un certificado calificado de persona jurídica, validado en tiempo real con los servidores de la DGII, y respaldado por una **Representación Impresa (RI)** en PDF que contiene un código de seguridad alfanumérico (hash de 6 caracteres) y un código QR reglamentario para su verificación ciudadana.

### Estrategias de Implementación Evaluadas

| Estrategia | Esfuerzo Estimado | Complejidad Técnica | Certificación DGII Requerida | Costo de Mantenimiento |
| :--- | :---: | :---: | :---: | :--- |
| **Opción A: Integración vía Proveedor Autorizado (PAC / API REST)** *(Recomendada)* | **3 a 5 semanas** | **Media** | No (el proveedor ya cuenta con homologación de DGII) | Bajo (costo por consumo de API / volumen mensual) |
| **Opción B: Desarrollo In-House directo contra DGII** | **3 a 5 meses** | **Muy Alta** | Sí (proceso formal de homologación de más de 100 pruebas) | Alto (gestión de certificados, contingencias offline y actualizaciones de esquemas XSD) |

> **Recomendación Estratégica:** Implementar la **Opción A (API de Proveedor Autorizado)** mediante proveedores certificados en RD como *Alanube, GuruSoft (EDOC), Alegra o FacturaTech*. Esto reduce drásticamente el tiempo de desarrollo, elimina el riesgo de certificaciones fallidas y simplifica la firma digital criptográfica de los XMLs.

---

## 2. Tipos de Comprobantes Fiscales Electrónicos Aplicables

Para las operaciones habituales en Cambialó RD se requerirán principalmente los siguientes tipos de e-CF:

1. **E31 - Factura de Crédito Fiscal Electrónica (B2B):**
   * Se emite cuando el comprador es una empresa o persona física registrada que requiere sustentar costos/gastos o crédito de ITBIS.
   * Requiere de forma obligatoria el **RNC válido** y la **Razón Social** del cliente.
2. **E32 - Factura de Consumo Electrónica (B2C):**
   * Se emite a consumidores finales que compran artículos o pagan servicios en la plataforma.
   * No requiere RNC/Cédula si el monto total es menor a RD$ 250,000.
3. **E34 - Nota de Crédito Electrónica:**
   * Utilizada para anular o ajustar facturas ante cancelaciones de órdenes, devoluciones de artículos o disputas resueltas a favor del comprador.
   * Debe hacer referencia estricta al `e-NCF` original modificado.

---

## 3. Flujo Funcional de Emisión (Web & App Móvil)

```
       [Usuario inicia Checkout en Web o Móvil]
                         │
                         ▼
             ¿Desea Comprobante Fiscal?
            ┌────────────┴────────────┐
            ▼                         ▼
   [Consumidor Final (E32)]  [Crédito Fiscal (E31)]
            │                         │
            │               * Ingrese RNC (9 u 11 dígitos)
            │               * Consulta API DGII (Auto-llena Razón Social)
            └────────────┬────────────┘
                         ▼
        [Procesamiento del Pago en Azul]
                         │
                         ▼
            ¿Pago Aprobado (AuthCode)?
            ┌────────────┴────────────┐
            ▼                         ▼
         [ NO ]                    [ SÍ ]
            │                         │
     Cancela Orden                    ▼
                        [Job Asíncrono en Laravel Queue]
                                      │
                                      ▼
                        [Llamada API Proveedor e-CF]
                        - Valida montos e ITBIS
                        - Asigna secuencia e-NCF
                        - Firma digitalmente el XML
                        - Valida en Web Service DGII
                                      │
                                      ▼
                        [Respuesta Exitosa de DGII]
                        - Guarda TrackId y Código Seguridad
                        - Genera PDF reglamentario con QR
                        - Notifica al cliente por Email
                                      │
                                      ▼
            [Disponible en Historial Web y App Móvil]
```

---

## 4. Desglose del Esfuerzo Técnico por Componente

### 4.1. Base de Datos y Backend (Laravel) — *~40% del esfuerzo*
* **Migraciones de Base de Datos:**
  * Crear tabla `comprobantes_fiscales` (o ampliar `pagos_compra`) con campos:
    * `id_pago_compra` (UUID de la orden).
    * `tipo_ecf` (E31, E32, E34).
    * `e_ncf` (Secuencia emitida, ej. `E310000000045`).
    * `rnc_comprador`, `razon_social_comprador`.
    * `codigo_seguridad` (Hash alfanumérico emitido por DGII).
    * `track_id` y `estado_dgii` (`Aceptado`, `Rechazado`, `En proceso`).
    * `xml_url` y `pdf_url` (Almacenamiento de archivos fiscales).
* **Servicio de Facturación (`FacturacionElectronicaService`):**
  * Conexión segura (API Key / OAuth) con el proveedor de facturación electrónica.
  * Endpoint interno para validación de RNC/Cédula contra la base de datos de contribuyentes de la DGII.
  * Despacho asíncrono vía colas (`Queue::push`) tras el evento `pagoAprobado` en `PagoRedirectController`.
* **Manejo de Reversos / Devoluciones:**
  * Integrar la emisión de Notas de Crédito electrónicas (`E34`) en caso de devoluciones o cancelaciones de órdenes ya facturadas.
* **Generación de Representación Impresa (RI):**
  * Actualizar la vista `resources/views/historial/factura_pdf.blade.php` para cumplir con la norma técnica de la DGII:
    * RNC, Razón Social y Domicilio Fiscal de Cambialó RD.
    * Secuencia e-NCF y fecha de vencimiento de la secuencia.
    * Código de seguridad de 6 caracteres.
    * Código QR con URL hacia el portal de consulta de la DGII (`https://ecf.dgii.gov.do/consultatimbre?...`).

### 4.2. Plataforma Web (Blade / JavaScript) — *~20% del esfuerzo*
* **Pantalla de Checkout:**
  * Selector desplegable: *Consumidor Final (por defecto)* o *Crédito Fiscal*.
  * Si selecciona *Crédito Fiscal*: campo para ingresar RNC con máscara de entrada y validación automática vía AJAX para autocompletar la Razón Social.
* **Historial de Compras (`/historial`):**
  * Mostrar el e-NCF asignado en la lista de compras.
  * Botón para descargar el PDF fiscal oficial y el archivo XML firmado.

### 4.3. Aplicación Móvil (Flutter / Dart) — *~20% del esfuerzo*
* **Pantalla de Checkout Móvil:**
  * Componente interactivo para selección del tipo de comprobante.
  * Input de RNC con validación de longitud (9 dígitos jurídicas / 11 dígitos personas físicas) y debounce para consulta de razón social.
* **Historial y Detalle de Orden Móvil:**
  * Visualización del e-NCF en el resumen de la compra.
  * Descarga o visualización directa del PDF con visor nativo o apertura en navegador.

### 4.4. Panel de Administración y Contabilidad (ERP) — *~20% del esfuerzo*
* **Módulo de Ventas / ERP:**
  * Nueva columna con el e-NCF y estado de recepción ante la DGII.
  * Filtro avanzado por tipo de comprobante (E31 vs E32).
  * Panel de contingencias: botón para reintentar el envío de comprobantes que quedaron pendientes por caídas temporales de los servidores de la DGII.
  * Exportación de reportes para el Formato 607 (Libro de Ventas) de la DGII.

---

## 5. Cronograma y Estimación de Tiempos (Ruta API PAC)

Asumiendo la ruta recomendada con un proveedor de API autorizado:

| Fase | Tareas Principales | Duración |
| :--- | :--- | :---: |
| **Fase 1: Preparación y Contratos** | Contratación del proveedor PAC, obtención del Certificado Digital calificado de la empresa en RD (Avansi o Cámara de Comercio) y solicitud de secuencias e-CF en el portal web de la DGII. | **1 semana** *(trámite administrativo)* |
| **Fase 2: Backend y Base de Datos** | Migración de esquema, cliente API del proveedor, emisión en background en `PagoRedirectController` y adaptación del PDF con QR oficial. | **1.5 semanas** |
| **Fase 3: Checkout Web y Validación RNC** | Modificación de la pantalla de checkout web, validación de RNC en tiempo real y descarga de comprobantes en el historial. | **1 semana** |
| **Fase 4: Aplicación Móvil (Flutter)** | Integración de campos de comprobante en el checkout móvil y visualización en el detalle de la orden. | **1 semana** |
| **Fase 5: Pruebas y Pase a Producción** | Pruebas en sandbox con compras ficticias, verificación en el ambiente de pruebas de DGII y despliegue final. | **0.5 semanas** |
| **TOTAL ESTIMADO** | | **~4 a 5 semanas** |

---

## 6. Definición Tributaria Previa Necesaria

Antes de iniciar el desarrollo técnico, es indispensable definir con el asesor contable/fiscal de Cambialó RD la naturaleza de la facturación según el modelo marketplace:

1. **Modelo Intermediario / Marketplace:**
   * Si los artículos vendidos pertenecen a usuarios vendedores independientes, Cambialó RD solo debe emitir e-CF por sus ingresos propios: **comisión por intermediación** y/o el **servicio de transporte/envío**.
2. **Modelo Venta Directa:**
   * Si Cambialó RD es quien comercializa y cobra la totalidad del producto como tienda propia, debe emitir el e-CF por el **monto total del artículo + ITBIS (18%)**.

---

*Documento preparado para el equipo de desarrollo y administración de Cambialó RD.*
