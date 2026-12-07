@echo off
rem Public HTTPS address for the local XAMPP vhost (127.0.0.1:8118) through a free Cloudflare quick tunnel.
rem The address changes every time this starts; copy it from the line that ends in trycloudflare.com.
"C:\Program Files (x86)\cloudflared\cloudflared.exe" tunnel --no-autoupdate --url http://127.0.0.1:8118
