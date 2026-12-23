/// <reference types="vitest/config" />
import { fileURLToPath, URL } from 'node:url'
import react from '@vitejs/plugin-react'
import { defineConfig } from 'vite'

const apiTarget = process.env.STOCKWISE_API_PROXY ?? 'http://127.0.0.1:8001'

// https://vite.dev/config/
export default defineConfig({
  plugins: [react()],
  resolve: {
    alias: {
      '@': fileURLToPath(new URL('./src', import.meta.url)),
    },
  },
  server: {
    host: '127.0.0.1',
    port: 5173,
    proxy: {
      // Dev: forward API + Sanctum routes to the Laravel backend so the SPA
      // and API share an origin during development. Playwright points it at its own
      // backend (e2e database) through STOCKWISE_API_PROXY, see playwright.config.ts.
      '/api': { target: apiTarget, changeOrigin: true },
      '/sanctum': { target: apiTarget, changeOrigin: true },
    },
  },
  test: {
    // dates in the tests are WIB, like the users; without this a UTC machine (GitHub Actions) shows other times
    env: { TZ: 'Asia/Jakarta' },
    environment: 'jsdom',
    globals: true,
    setupFiles: ['./src/test/setup.ts'],
    css: true,
    exclude: ['e2e/**', 'node_modules/**'],
  },
})
