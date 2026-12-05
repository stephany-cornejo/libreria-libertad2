import react from '@vitejs/plugin-react'
import { defineConfig } from 'vite'

// https://vite.dev/config/
// El build se publica dentro de Laravel (backend/public/spa) para servir la aplicación y la API
// desde el mismo dominio. Laravel responde index.html para cualquier ruta de la SPA.
export default defineConfig(({ command }) => ({
  plugins: [react()],
  base: command === 'build' ? '/spa/' : '/',
  build: {
    outDir: '../backend/public/spa',
    emptyOutDir: true,
  },
}))
