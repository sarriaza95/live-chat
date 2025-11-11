=== Live Chat Shortcode (Anon Global) ===
Contributors: growteam
Tags: chat, live chat, shortcode, anonymous, wordpress
Requires at least: 5.8
Tested up to: 6.7
Stable tag: 2.5
License: GPLv2 or later


Plugin que permite agregar un chat en vivo anónimo en cualquier página mediante shortcode.


== Description ==
Este plugin agrega un chat en vivo en cualquier parte del sitio mediante el shortcode:[live_chat]

**Características principales:**
* Chat global compartido entre todos los usuarios.
* Compatible con usuarios anónimos (no requiere login).
* Refresco automático y deduplicación de mensajes.
* Botón de borrar solo visible para administradores.
* Sin dependencia de cache gracias a headers y cache-buster.


== Installation ==
1. Subir la carpeta `live-chat-shortcode-v2_5-anon-global` al directorio `/wp-content/plugins/`.
2. Activar el plugin desde el menú 'Plugins' en WordPress.
3. Agregar el shortcode `[live_chat]` donde se desee mostrar el chat.


== Changelog ==
= 2.5 (2025-11-11) =
* Se fuerza el room global `slc_global`.
* Soporte para usuarios anónimos (sin validación de nonce).
* Añadido header `no-cache` y cache-buster en fetch.
* Fix de botones de acción posicionados dentro del contenedor.
* Dedupe de mensajes y prevención de inicialización doble.


== Credits ==
Desarrollado por Grow Sitios (Jose Arriaza)
