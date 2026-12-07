import axios from 'axios';

// En producción el frontend se sirve desde el mismo dominio que la API (backend/public/spa),
// así que las rutas son relativas y la cookie de sesión es del mismo sitio.
// En desarrollo, Vite corre en :5173 y Laravel en :8000 con el mismo nombre de host,
// para que las cookies de sesión funcionen tanto en localhost como en 127.0.0.1.
// VITE_API_URL permite apuntar a otro servidor si hiciera falta.
const baseURL = import.meta.env.VITE_API_URL
  ?? (import.meta.env.DEV ? `${window.location.protocol}//${window.location.hostname}:8000` : '');

const api = axios.create({
  baseURL,
  withCredentials: true,
  withXSRFToken: true,
  headers: {
    Accept: 'application/json',
  },
});

export default api;
