import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import { VitePWA } from 'vite-plugin-pwa'

export default defineConfig({
  plugins: [
    vue(),
    VitePWA({
      registerType: 'autoUpdate',
      workbox: {
        // Symfony serves these routes; the cached Vue shell would render blank.
        // Workbox matches pathname + search, including EasyAdmin's query string.
        navigateFallbackDenylist: [/^\/(?:admin|api)(?:\/|\?|$)/],
      },
      manifest: {
        name: 'AccessApp',
        short_name: 'AccessApp',
        description: 'AccessApp',
        theme_color: '#41b883',
        icons: [{ src: '/icon.svg', sizes: 'any', type: 'image/svg+xml', purpose: 'any' }],
      },
    }),
  ],
  server: {
    proxy: {
      // Proxy API calls to the Symfony backend (docker compose, port 8080)
      '/api': {
        target: 'http://localhost:8080',
        changeOrigin: true,
      },
      // Mercure hub served by the backend's Caddy; EventSource subscriptions
      // for live node approval updates go through here in development.
      '/.well-known/mercure': {
        target: 'http://localhost:8080',
        changeOrigin: true,
      },
    },
  },
})
