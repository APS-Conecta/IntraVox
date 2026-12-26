# IntraVox

Intranet de la organización — fork propio de IntraVox (páginas colaborativas con editor visual de arrastre), aplicación Nextcloud 34 para el personal del CESFAM.

[![Estado de CI](https://github.com/APS-Conecta/IntraVox/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/APS-Conecta/IntraVox/actions/workflows/ci.yml)
[![Última versión](https://img.shields.io/github/v/release/APS-Conecta/IntraVox)](https://github.com/APS-Conecta/IntraVox/releases/latest)
[![Licencia AGPL-3.0](https://img.shields.io/badge/licencia-AGPL--3.0-blue)](https://github.com/APS-Conecta/IntraVox/blob/main/LICENSE)

![Portada «Inicio» de la intranet en IntraVox](https://aps-conecta.github.io/documentation/_images/intravox.png)

## Qué hace

- Publica la intranet del establecimiento dentro de Nextcloud: cada página es una carpeta con su archivo JSON y su carpeta `_media/`, dentro de una carpeta de grupo, y hereda lo que Nextcloud da a una carpeta: compartir, ACL, versiones y papelera.
- Arma cada página con doce widgets en un editor visual de arrastre: texto, título, imagen, enlaces, separador, vídeo, noticias, personas, calendario, fuente, historia fotográfica e historia de archivos.
- Respecto del original, fija los idiomas por defecto en `['es', 'en']`, con el español como principal, toma el nombre de la carpeta de grupo del valor `groupfolder_name` y deja al administrador los grupos de una carpeta de grupo que ya existía.
- Respecto del original, agrega la siembra gestionada (`occ intravox:import --skip-existing` nunca sobrescribe una página, un archivo ni una imagen existente) y los muros: el servidor rechaza eliminar o mover una página con `"protected": true`, y `occ intravox:protect` pone o quita esa marca.
- Respecto del original, agrega a mano los textos en español que el original aún no traduce y se publica como versión firmada, verificable con la clave pública de aplicaciones de la suite (`apps.pub`).

## Estructura

```text
IntraVox/
├── .github/           flujos de CI, de traducciones y de publicación, y esta página
├── .githooks/         hook de pre-commit que bloquea archivos secretos
├── .tx/               configuración de Transifex del original
├── appinfo/           manifiesto de la aplicación (info.xml) y rutas
├── css/               estilos
├── demo-data/         contenido de demostración del original, por idioma
├── docs/              documentación técnica del fork, en inglés, y su ADR-0001
├── img/               íconos de la aplicación
├── l10n/              traducciones de la interfaz
├── lib/               servidor en PHP: controladores, servicios y comandos occ
├── screenshots/       capturas del original
├── scripts/           guardias de compilación, generadores y ejecutores de pruebas
├── showcases/         sitios de ejemplo del original para importar
├── src/               interfaz en Vue
├── templates/         plantillas PHP de las páginas
├── tests/             pruebas unitarias, de integración, de rendimiento y de navegador
├── translationfiles/  plantilla de traducción (.pot)
├── AGENTS.md          reglas de trabajo para agentes, en inglés
├── CHANGELOG.md       registro de cambios
├── CONTEXT.md         glosario del dominio, en inglés
├── NOVEDADES.md       novedades de cada versión, en español
├── README.md          README del original, con dos ajustes del fork
├── composer.json      dependencias y scripts de PHP
└── package.json       dependencias y scripts de JavaScript
```

## Requisitos

- Nextcloud 34 con la aplicación Carpetas de equipo (`groupfolders`); `appinfo/info.xml` admite de Nextcloud 32 a 35.
- PHP 8.2 o posterior (`composer.json` y `appinfo/info.xml`); CI prueba con PHP 8.2.
- Para desarrollar: Composer 2 y Node.js 24, la versión con la que compila la publicación; las guardias de interfaz de CI corren en Node.js 20.

## Instalación

### En la suite

La suite APS Conecta Gestión instala IntraVox desde su versión firmada; vea [gestion-aio](https://github.com/APS-Conecta/gestion-aio).

### En un Nextcloud 34 existente

En Debian o Ubuntu, con Nextcloud instalado en `/var/www/nextcloud`:

1. Descargar la versión firmada y la clave pública de la suite, y verificarlas:

   ```bash
   sudo apt-get update && sudo apt-get install -y signify-openbsd
   cd /tmp
   for f in intravox.tar.gz info.xml SHA256SUMS SHA256SUMS.minisig; do curl -fsSLO "https://github.com/APS-Conecta/IntraVox/releases/latest/download/$f"; done
   curl -fsSLO https://raw.githubusercontent.com/APS-Conecta/gestion-aio/main/aps/provisionador/apps.pub
   signify-openbsd -V -p apps.pub -m SHA256SUMS -x SHA256SUMS.minisig
   sha256sum -c SHA256SUMS
   ```

2. Habilitar Carpetas de equipo, copiar la aplicación y habilitarla:

   ```bash
   sudo -u www-data php /var/www/nextcloud/occ app:enable groupfolders
   sudo tar -xzf intravox.tar.gz -C /var/www/nextcloud/apps
   sudo chown -R www-data:www-data /var/www/nextcloud/apps/intravox
   sudo -u www-data php /var/www/nextcloud/occ app:enable intravox
   ```

## Inicio rápido de desarrollo

1. Clonar el repositorio: `git clone https://github.com/APS-Conecta/IntraVox.git && cd IntraVox`.
2. Instalar las dependencias de PHP: `composer install`.
3. Revisar la sintaxis de PHP: `find lib tests -name '*.php' -print0 | xargs -0 -n1 -P4 php -l > /dev/null`.
4. Ejecutar las pruebas unitarias: `composer test:unit`.
5. Ejecutar el análisis estático: `composer lint:phpstan`.
6. Instalar las dependencias de JavaScript y compilar la interfaz, con sus guardias previas: `npm ci && npm run build`.
7. Regenerar la tabla de rutas y comprobar que el árbol queda limpio, sin ninguna línea de `git status`: `npm run route-table && git status --porcelain`.

El job `packaging` de `.github/workflows/ci.yml` ejecuta además la autoprueba del guardián de empaquetado. El job `package` de `.github/workflows/release.yml` ejecuta ese guardián sobre el archivo ya empaquetado. El job `browser` de `.github/workflows/browser.yml` comprueba además las páginas en un navegador con axe (WCAG 2.1 AA), repartido en trabajos paralelos, cada uno con su instancia Nextcloud 34 desechable con esta versión de IntraVox; `npm run test:browser` corre la misma comprobación completa localmente.

## Publicación de versiones

Una versión es una etiqueta `v` más la versión de `appinfo/info.xml`; `.github/workflows/release.yml` la compila, la empaqueta, la firma y la publica.

1. Fijar la versión nueva (aquí, 3.2.3) en `appinfo/info.xml`, `package.json`, `openapi.json` y `package-lock.json`:

   ```bash
   npm run version:sync -- 3.2.3
   ```

2. Registrar los cambios de la versión en `CHANGELOG.md`, escribir en `NOVEDADES.md` la sección `## 3.2.3 - AAAA-MM-DD` con lo que nota una persona (sin ella, `release.yml` falla) y fusionar el pull request en `main`.
3. Crear y publicar la etiqueta desde `main`; solo un administrador de la organización puede crear una etiqueta `v*` (conjunto de reglas `v-tags-owner-only`):

   ```bash
   git switch main
   git pull
   git tag v3.2.3
   git push origin v3.2.3
   ```

4. Aprobar la ejecución como revisor obligatorio del entorno `release`: el flujo comprueba que la etiqueta coincida con `appinfo/info.xml`, firma `SHA256SUMS` con la clave de aplicaciones, la comprueba contra `apps.pub` de la suite y publica `intravox.tar.gz`, `info.xml`, `SHA256SUMS` y `SHA256SUMS.minisig`.

## Documentación

- [IntraVox](https://aps-conecta.github.io/documentation/desarrollo/intravox.html): la página del repositorio en el sitio, con sus contratos y las diferencias del fork.
- [Inicio (IntraVox)](https://aps-conecta.github.io/documentation/usuario/inicio.html): el manual de uso de la portada de la intranet.
- [Novedades de IntraVox](https://aps-conecta.github.io/documentation/proyecto/novedades/intravox.html): los cambios visibles, agrupados por versión.

## Proyecto original

Este repositorio es un fork de IntraVox, de VoxCloud: [nextcloud/IntraVox](https://github.com/nextcloud/IntraVox). Su [README](https://github.com/nextcloud/IntraVox/blob/main/README.md) es también el `README.md` de la raíz de este repositorio, con dos ajustes del fork: los datos de demostración vienen dentro del paquete y la compilación continua se inicia con `npm run watch`. Lo que este fork cambia y por qué está en su [ADR-0001](https://github.com/APS-Conecta/IntraVox/blob/main/docs/adr/0001-fork-with-local-features.md), en inglés.

## Licencia

`AGPL-3.0`, en [LICENSE](https://github.com/APS-Conecta/IntraVox/blob/main/LICENSE). Los componentes de terceros que lleva la aplicación y sus licencias están en [THIRD-PARTY-NOTICES.md](https://github.com/APS-Conecta/IntraVox/blob/main/THIRD-PARTY-NOTICES.md). Vea el [aviso legal](https://aps-conecta.github.io/documentation/aviso.html).
