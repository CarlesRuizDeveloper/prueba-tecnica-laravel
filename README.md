# PRUEBA TÉCNICA

Proyecto backend desarrollado en **Laravel 12** para la prueba técnica.

El objetivo del proyecto es resolver un flujo completo y realista de **importación de productos desde un CSV**, asegurando la validación de los datos, evitando estados inconsistentes durante el proceso y permitiendo posteriormente la **consulta de productos por categoría o por identificador**, teniendo en cuenta el idioma (`locale`).

El enunciado original de la prueba se incluye en `docs/enunPrueba técnica.pdf`.

---

## 🛠️ Tecnologías

El proyecto está construido con las siguientes tecnologías:

- PHP 8.2
- Laravel 12
- MySQL
- Sistema de colas de Laravel (jobs asíncronos)

---

## 🚀 Cómo ejecutar el proyecto

Para probar el proyecto en local:

1. Clonar el repositorio y situarse en la raíz del proyecto.
2. Instalar dependencias:

    ```bash
    composer install
    ```

3. Configurar el entorno:

    ```bash
    cp .env.example .env
    php artisan key:generate
    ```

    Además de la configuración estándar de base de datos, el proceso de importación utiliza las siguientes variables:

- `CSV_IMPORT_MAX_ERRORS`: número máximo de errores permitidos antes de abortar la importación.
- `CSV_IMPORT_TIMEOUT_SECONDS`: tiempo máximo de ejecución de la importación.

4. Ejecutar migraciones:

    ```bash
    php artisan migrate
    php artisan db:seed --class=LanguagesSeeder
    ```

5. Lanzar la importación del CSV:

    ```bash
    php artisan import:csv private/productos_1m.csv
    ```

6. Arrancar el worker de colas:

    ```bash
    php artisan queue:work --queue=imports --timeout=0 --memory=1024 --stop-when-empty
    ```

---

## 📄 Formato del CSV

El CSV debe cumplir **exactamente** el formato definido en el enunciado.

## Cabecera obligatoria:

```
categoría,nombre,descripción,precio,stock,fecha_ultima_venta
```

Principales validaciones aplicadas:

- La cabecera es obligatoria y debe coincidir exactamente con la del enunciado.

- Cada fila debe tener 6 columnas.

- Se distinguen filas de categoría y filas de producto según el patrón del CSV (categoría en bloque vs producto).

- Un producto debe pertenecer a una categoría; si no hay categoría activa y la columna A está vacía, la fila es inválida.

- En filas de producto, descripción, precio, stock y fecha_ultima_venta son obligatorios.

- El precio debe ser numérico y usar punto decimal (no se admite coma).

- El stock debe ser un entero.

- La fecha debe tener el formato YYYY-MM-DD HH:MM:SS.

- El fichero se procesa línea a línea y la importación se detiene si se supera el límite de errores o el timeout configurado.

---

## 🗄️ Modelo de datos

El modelo de datos se ha planteado separando **tablas finales** y **tablas temporales (TMP)**.

Durante la importación, los datos se insertan primero en tablas temporales. Solo cuando el CSV ha sido validado correctamente se consolidan los datos en las tablas finales. Este enfoque evita que un CSV inválido deje el sistema con datos parciales.

Tablas finales:

- `categories`
- `products`
- `languages`
- `product_translations`

Tablas temporales:

- `tmp_categories`
- `tmp_products`
- `tmp_product_translations`

Relaciones principales:

- Una categoría puede tener muchos productos.
- Un producto puede tener varias traducciones, una por idioma.
- Cada traducción es única por la combinación `(product_id, language_id)`.

El siguiente diagrama muestra el modelo completo, incluyendo las tablas temporales utilizadas durante la importación:

![Modelo de datos](docs/tablas_y_relaciones.png)

---

## 🔄 Flujo de importación

La importación se divide en dos fases claramente diferenciadas:

**Carga en tablas temporales (TMP)**
La importación del CSV se realiza inicialmente sobre tablas temporales (`tmp_*`), y únicamente tras una validación completa se consolidan los datos en las tablas finales.

**Consolidación a tablas finales**
Una vez finalizada la importación y validación, los datos se consolidan en las tablas finales, garantizando la coherencia entre categorías, productos y traducciones.

Este planteamiento permite reintentos controlados y facilita la detección de errores sin comprometer los datos definitivos.

---

## 🧩 Comandos disponibles

### Importación completa

```bash
php artisan import:csv {path}
```

Este comando ejecuta el flujo completo: importación del CSV en tablas temporales y posterior consolidación en tablas finales.

### Comando auxiliar de consolidación

```bash
php artisan import:merge
```

Este comando permite ejecutar únicamente la fase de consolidación desde tablas temporales a finales.

Resulta útil, por ejemplo, si la importación del CSV ha finalizado correctamente pero el proceso de consolidación se ha interrumpido, o si es necesario reintentar el merge sin volver a procesar el fichero completo.

---

## 📡 Endpoints disponibles

### Productos por categoría

```
GET /categories/{category}/products?locale=es|en|fr
```

Ejemplo de respuesta correcta:

```json
{
    "category_id": 1,
    "locale": "es",
    "products": [
        {
            "id": 10,
            "category_id": 1,
            "price": "19.99",
            "stock": 5,
            "last_sold_at": "2025-01-10 12:30:00",
            "name": "Producto ejemplo",
            "description": "Descripción en español"
        }
    ]
}
```

Errores posibles:

- `422` si el locale no está soportado.
- `404` si la categoría no existe.

---

### Producto por id

```
GET /products/{product}?locale=es|en|fr
```

Ejemplo de respuesta correcta:

```json
{
    "product_id": 10,
    "locale": "en",
    "product": {
        "id": 10,
        "category_id": 1,
        "price": "19.99",
        "stock": 5,
        "last_sold_at": "2025-01-10 12:30:00",
        "name": "Sample product",
        "description": "English description"
    }
}
```

Errores posibles:

- `422` si el locale no está soportado.
- `404` si el producto no existe.

---

## 🧠 Decisiones técnicas

- El CSV se trata como un contrato de entrada estricto, validando cabecera, estructura y formato de datos antes de permitir la consolidación.
- * Se utilizan **tablas temporales** para aislar la importación y evitar inconsistencias en los datos finales.  
  Este enfoque evita mantener transacciones largas sobre tablas finales durante importaciones de gran volumen.
- La importación se ejecuta de forma **asíncrona** mediante jobs en cola, al tratarse de un proceso potencialmente costoso.
- Las consultas de la API se realizan exclusivamente sobre tablas finales, de modo que el estado de una importación en curso no afecta a las respuestas expuestas por los endpoints.
- Los controladores se limitan a validar la entrada y delegar la lógica de consulta en servicios específicos, evitando acoplar lógica de negocio o consultas complejas a la capa HTTP.
- Las consultas de lectura se centralizan en un servicio de consulta, priorizando claridad y control explícito de las joins necesarias.
- El soporte multi-idioma se modela explícitamente a nivel de base de datos mediante tablas de idiomas y traducciones, permitiendo extender el conjunto de idiomas sin modificar la estructura de datos.
- Los límites de error y tiempo de ejecución de la importación son configurables por entorno, permitiendo adaptar el proceso sin cambios de código.

---

## 🧪 Validación y control de errores

- Límite máximo de errores configurable por entorno.
- Timeout configurable para evitar procesos de importación no acotados.
- Registro de logs detallados en cada fase del proceso.

Variables de entorno relevantes:

- `CSV_IMPORT_MAX_ERRORS`
- `CSV_IMPORT_TIMEOUT_SECONDS`
