import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'

// Saat development (npm run dev), request /api diteruskan ke container nginx (port 8080)
// sehingga cookie session tetap satu origin.
export default defineConfig({
  plugins: [vue()],
  server: {
    port: 5173,
    proxy: {
      '/api': {
        target: process.env.VITE_API_TARGET || 'http://localhost:8080',
        changeOrigin: false,
      },
    },
  },
  build: {
    sourcemap: false,
    // Jangan sisipkan font/gambar sebagai data: URI, agar lolos Content-Security-Policy.
    assetsInlineLimit: 0,
  },
})
