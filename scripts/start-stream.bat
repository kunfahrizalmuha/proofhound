@echo off
rem Real-time watchlist over the CoinGecko WebSocket. Keep this window open.
cd /d "%~dp0.."
node bin\stream.mjs
