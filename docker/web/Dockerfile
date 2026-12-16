# Tahap 1: build frontend Vue
FROM node:22-alpine AS build
WORKDIR /app
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY frontend/ ./
RUN npm run build

# Tahap 2: nginx menyajikan hasil build + meneruskan /api ke PHP-FPM
FROM nginx:1.27-alpine

# Nginx perlu membaca file dokumen milik www-data (gid 82) lewat X-Accel-Redirect.
RUN addgroup nginx www-data

COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY docker/nginx/security-headers.conf /etc/nginx/snippets/security-headers.conf
COPY --from=build /app/dist /usr/share/nginx/html
