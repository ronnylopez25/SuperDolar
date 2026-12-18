# SuperDolar — Backend API REST, Control de Licencias Android & Panel Admin (PHP 8.2 + PostgreSQL + Docker)

[![PHP 8.2](https://img.shields.io/badge/PHP_8.2-Strict_Types-777bb4?style=for-the-badge&logo=php)](https://www.php.net/)
[![PostgreSQL](https://img.shields.io/badge/PostgreSQL-PDO_SSL-336791?style=for-the-badge&logo=postgresql)](https://www.postgresql.org/)
[![Docker](https://img.shields.io/badge/Docker-Render_Cloud-2496ed?style=for-the-badge&logo=docker)](https://render.com)
[![Android Client](https://img.shields.io/badge/Cliente_Móvil-Android_Kotlin%2FXML-3ddc84?style=for-the-badge&logo=android)](https://developer.android.com)

Backend en la nube y panel administrativo que impulsa la aplicación móvil nativa **SuperDolar para Android (Kotlin/XML)**. Gestiona el registro de dispositivos, activación automática de pruebas gratuitas, validación criptográfica de sesiones y sincronización en tiempo real del estado de licencias comerciales.

---

## 🎯 Problema que Resuelve

Al distribuir aplicaciones Android comerciales (APK) fuera o dentro de tiendas para comercios y usuarios en Latinoamérica, se requiere un servidor ligero, seguro y tolerante a fallos que controle **pruebas gratuitas por dispositivo (`device_id`)**, evite abusos de reactivación y permita activar, extender o suspender suscripciones en segundos desde un panel web administrativo.

---

## 🏗️ Arquitectura del Ecosistema SuperDolar

1. **Cliente Móvil Android (Kotlin / XML en Android Studio):**
   - Consumo asíncrono de la API REST JSON sobre HTTPS.
   - Vinculación segura de identificador de dispositivo (`device_id`), registro rápido de usuario y verificación de vigencia al iniciar y en segundo plano.
2. **API REST de Licenciamiento (`api_verificar.php` y `api/`):**
   - Endpoints JSON tipados (`declare(strict_types=1)`) con manejo estricto de códigos HTTP, CORS y respuestas estandarizadas (`register`, `sync_license`, `send_code`).
   - Activación automática de prueba gratuita de 3 días y cálculo exacto de días restantes (`dias_restantes`, estados `authorized` / `expired`).
3. **Panel Administrativo Web (`index.php`, `acciones.php`, `login.php`):**
   - Autenticación administrativa protegida mediante variables de entorno y sesiones seguras.
   - Activación, renovación, bloqueo y auditoría de usuarios y dispositivos registrados en PostgreSQL.
4. **Infraestructura Contenerizada (`Dockerfile`):**
   - Imagen lista para producción basada en `php:8.2-apache` con extensiones `pdo_pgsql`, `pdo_sqlite` y `openssl` precompiladas para despliegue directo en **Render**.

---

## 🛠️ Stack Tecnológico

- **Backend:** PHP 8.2 (`strict_types=1`), PDO con sentencias preparadas (`ATTR_EMULATE_PREPARES => false`), JSON REST API.
- **Base de Datos:** PostgreSQL en la nube con conexión cifrada (`sslmode=require`) — esquema incluido en `database.sql`.
- **Contenedores & Cloud:** Docker (`Dockerfile` optimizado), Apache `mod_rewrite`, Render Cloud.
- **Integración Móvil:** App Android nativa desarrollada en Kotlin y layouts XML.

---

## 🚀 Despliegue con Docker o Render

1. **Clonar el repositorio:**
   ```bash
   git clone https://github.com/ronnylopez25/SuperDolar.git
   cd SuperDolar
   ```

2. **Configurar variables de entorno (basado en `.env.example`):**
   - `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD`
   - `SUPERDOLAR_ADMIN_USERNAME`, `SUPERDOLAR_ADMIN_PASSWORD`

3. **Inicializar esquema SQL en PostgreSQL:**
   Ejecutar el archivo `database.sql` sobre la instancia PostgreSQL.

4. **Construir y levantar contenedor Docker:**
   ```bash
   docker build -t superdolar-backend .
   docker run -p 8080:80 --env-file .env superdolar-backend
   ```

---

## 👨‍💻 Autor

**Ronny López** — Desarrollador Web Full-Stack, PWAs y Aplicaciones Android (APK)  
- GitHub: [@ronnylopez25](https://github.com/ronnylopez25)  
- Contacto directo (WhatsApp): [+58 414-2047037](https://wa.me/584142047037)
