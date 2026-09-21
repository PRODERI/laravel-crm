# Tarea: cargar ventas faltantes y corregir fechas de venta en el CRM (Laravel)

> Documento para Claude Code. Trabaja en el repo del CRM. Los archivos de datos están en esta misma carpeta.
> Idioma de trabajo: español. Seguir las reglas del `CLAUDE.md` del repo (Form Requests, Services, tests, SQL parametrizado, migraciones reversibles).

## 1. Contexto

El CRM (pipeline "GESTION AFILIADOS - ACOFICUM") se alimenta de un importador CSV (separador `;`, UTF-8 con BOM, CRLF, todos los campos entre comillas, 185 columnas). Se comparó `leads_produccion.json` (foto de producción del 21/09/2026, 3.298 negociaciones) contra los Excel de ventas de julio–septiembre 2026. Resultado:

- **21 ventas de septiembre** existen en la app solo como lead abierto (no como CERRADO GANADO).
- **280 negociaciones CERRADO GANADO no tienen `custom_fields.fecha_venta`**. De ellas, **52** tienen la fecha en los Excel (35 de septiembre + 17 de julio/agosto); las otras 228 son cierres de enero a agosto migrados de Bitrix y no están en ningún Excel.
- **Causa raíz de las 35 de septiembre**: el importador solo interpreta fechas en `dd/mm/aaaa` (fecha-hora: `dd/mm/aaaa hh:mm:ss am|pm`). Las 16 filas de Mariana venían así y quedaron bien (fecha_venta, closed_at, created_at correctos). Las 35 de Daniel venían en ISO (`aaaa-mm-dd hh:mm:ss`) y quedaron con `fecha_venta` y `closed_at` en null y `created_at` = fecha del import (21/09/2026 11:52).
- Las 228 restantes sin fecha_venta vienen de la migración de Bitrix, que no pobló ese campo.

## 2. Archivos de esta carpeta

| Archivo | Contenido |
|---|---|
| `ventas_faltantes_importar.csv` | 21 filas, formato del importador, fechas `dd/mm/aaaa`. Traen `ID` = `bitrix_deal_id` y `Etapa` = CERRADO GANADO. |
| `ventas_fechas_reimportar.csv` | 52 filas (35 sept + 17 jul/ago) con la fecha de venta correcta. En las 17 de jul/ago la fecha de cierre actual se conserva. |
| `actualizar_fechas_venta.csv` | Los mismos 52 como tabla simple (`;`): `app_id, bitrix_id, grupo, fecha_venta, closed_at_nuevo, created_at_real, closed_at_actual, fuente_fecha`. Para actualizar por comando sin pasar por el importador. |
| `participantes_compras_grupales_importar.csv` | OPCIONAL, 12 filas (11 personas) de compras grupales, `Ingreso` 0 para no duplicar ingresos. NO importar sin confirmación del usuario. |
| `conciliacion_ventas_vs_leads.xlsx` | Auditoría: Resumen, Cifra_real, Sept_a_importar (con ID de la app), Fechas_venta, Sin_fecha_sin_Excel, Notas, etc. |
| `leads_produccion.json` | Foto de producción del 21/09/2026 17:19 (solo lectura, referencia). |

## 3. Reglas antes de tocar datos

1. **Backup** de la tabla de negociaciones (y de contactos) antes de cualquier escritura.
2. Todo en **transacción** y con log estructurado (usuario, timestamp, acción, id afectado).
3. **No borrar** negociaciones. No inventar fechas para las 228 sin fuente.
4. Probar primero en local/staging con `leads_produccion.json` como referencia; en producción, primero **1–2 filas** (sugeridas: Bitrix `29867` del grupo Sept y `25137` del grupo Jul/Ago).
5. Las consultas SQL siempre parametrizadas / query builder.

## 4. Pasos

### Paso 1 — Entender el importador (no asumir)
- Ubicar la clase/servicio del importador CSV y el esquema real (tablas, casts de `custom_fields`, zona horaria; en el JSON, `closed_at` viene en UTC = medianoche de Bogotá + 5h).
- Confirmar por código: (a) qué formatos de fecha acepta, (b) **qué hace cuando el `ID` (bitrix_deal_id) ya existe**: actualiza, omite o duplica, (c) cómo resuelve el contacto (por email/teléfono).
- Reportar hallazgos al usuario antes de continuar con los pasos siguientes.

### Paso 2 — Endurecer el importador (código + tests)
- Aceptar también fechas ISO (`Y-m-d`, `Y-m-d H:i:s`) además de `d/m/Y` y `d/m/Y h:i:s a`, y **fallar con error visible** (fila y columna) si una fecha no se puede interpretar, en vez de dejar null en silencio.
- Definir explícitamente el comportamiento con `bitrix_deal_id` existente (recomendado: actualizar etapa, fechas y campos personalizados; nunca duplicar).
- Tests: fila con fecha `dd/mm/aaaa`, fila ISO, fecha inválida, ID existente, ID nuevo. Form Request / validación con mensajes en español.

### Paso 3 — Cargar las 21 ventas
- Importar `ventas_faltantes_importar.csv` (o aplicar el equivalente por código). Resultado esperado: las 21 negociaciones (que hoy están como lead abierto) pasan a **CERRADO GANADO** con `fecha_venta`, `closed_at` (Fecha de cierre) y `created_at` (Creado) del CSV, **sin crear duplicados**.
- Bitrix IDs: 29297, 28823, 28729, 28593, 28329, 27909, 25181, 22087, 21673, 29335, 29229, 28835, 28821, 28613, 28611, 28273, 27179, 26235, 25199, 24983, 23987.

### Paso 4 — Corregir fechas de las 52
- Aplicar `ventas_fechas_reimportar.csv` por el importador (si actualiza por ID) o `actualizar_fechas_venta.csv` por un comando artisan/seeder puntual.
- Para cada fila validar que `custom_fields.bitrix_deal_id` == `bitrix_id` del CSV antes de escribir; si no coincide, loguear y saltar.
- Grupo "Sept": poner `fecha_venta`, `closed_at` = fecha de venta y `created_at` = fecha real de creación. Grupo "Jul/Ago": solo `fecha_venta`; `closed_at` y `created_at` no se tocan.
- Caso especial: Bitrix `16183` (app #3284) quedó con `closed_at` = 21/09 por un cambio manual; debe quedar `closed_at` = `fecha_venta` = 03/09/2026.

### Paso 5 (opcional, preguntar al usuario) — Participantes de compras grupales
- `participantes_compras_grupales_importar.csv`: 8 personas no existen en la app, 3 existen como otro lead o venta (María Yolima Arango → app #862, Raquel Céspedes → app #161, Jessica Porras → app #14). Confirmar con el usuario si se crean como contactos con venta de valor 0 o solo como contactos.

### Paso 6 — Dashboards (revisar y proponer)
Las cifras del CRM no coinciden con el Excel porque cada vista usa una fecha distinta:
- "Ventas — Rendimiento Comercial": filtra por `closed_at`.
- "Tablero" y columna CERRADO GANADO del Kanban: filtran por `created_at` (excluyen ventas de septiembre creadas antes de septiembre).
- Excel/Informe: por fecha de venta.
Proponer (con tests) que todas usen la misma fecha de venta (`custom_fields.fecha_venta`, con `closed_at` como respaldo). No cambiar sin confirmación del usuario.

## 5. Cifras de verificación (deben cumplirse al terminar)

Antes: 395 negociaciones CERRADO GANADO por $317.964.220; 280 sin `fecha_venta`.

Después de los pasos 3 y 4 (sin duplicados):
- CERRADO GANADO: **416** (395 + 21), valor total **$339.959.470**.
- Ganados sin `fecha_venta`: **228** (280 − 52; las 21 nuevas ya traen fecha).
- Ventas 1–21 de septiembre 2026 por **fecha de venta**: **87 ventas, $82.305.670 con IVA ($70.793.000 sin IVA)**.
  - Daniel Arroyo: 56 ventas, $47.653.410 (sin IVA $40.939.000).
  - Mariana Marquez: 31 ventas, $34.652.260 (sin IVA $29.854.000).
- Las 35 ventas de Daniel del import del 21/09 deben quedar con `created_at` igual a la columna `Creado` del CSV (fecha real del Excel), no 21/09.
- Ninguna negociación con `bitrix_deal_id` repetido.

Consultas de comprobación (adaptar nombres a tu esquema, siempre parametrizadas):

```php
// ¿ya están las 21 como ganadas?
Deal::whereIn('custom_fields->bitrix_deal_id', $ids)->where('stage', 'CERRADO GANADO')->count(); // esperado 21

// duplicados por bitrix_deal_id
Deal::selectRaw("JSON_UNQUOTE(JSON_EXTRACT(custom_fields,'$.bitrix_deal_id')) as b, COUNT(*) c")
    ->groupBy('b')->havingRaw('COUNT(*) > 1')->get(); // esperado vacío

// ganados sin fecha_venta
Deal::where('stage', 'CERRADO GANADO')->whereNull('custom_fields->fecha_venta')->count(); // esperado 228
```

## 6. Qué NO hacer
- No importar `participantes_compras_grupales_importar.csv` sin confirmación.
- No rellenar `fecha_venta` de las 228 sin fuente (hoja `Sin_fecha_sin_Excel`) salvo que el usuario lo pida; la aproximación posible es la fecha de `closed_at`.
- No regenerar los CSV con fechas ISO (el importador actual las descarta).
- No subir el JSON ni los CSV al repositorio (contienen datos personales de clientes).

## 7. Entrega esperada
Resumen breve con: qué hace el importador con IDs existentes, cambios de código y tests añadidos, filas afectadas por paso, y el resultado de las consultas de la sección 5 comparado con lo esperado.
