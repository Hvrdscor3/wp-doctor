# WP Doctor

Plugin de WordPress de **solo lectura** que diagnostica fallas y lentitud, sobre todo en Elementor. Muestra los problemas y cómo corregirlos, en español. Se abre en **Herramientas → WP Doctor**.

## Instalación

1. Descarga `wp-doctor.zip` del [último release](https://github.com/Hvrdscor3/wp-doctor/releases/latest).
2. En WordPress: Plugins → Añadir nuevo → Subir plugin.

Las versiones siguientes aparecen en **Plugins** con el botón "Actualizar ahora". WordPress busca actualizaciones cada 12 h; para buscarlas al momento usa Escritorio → Actualizaciones → "Comprobar de nuevo".

## Publicar una versión

1. Sube el número de `Version:` en `wp-doctor.php`.
2. Haz commit.
3. Ejecuta `.\release.ps1 "Qué cambió"`.
