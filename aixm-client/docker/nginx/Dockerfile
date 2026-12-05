ARG NODE_VERSION=24.15.0

FROM node:${NODE_VERSION}-alpine AS build

WORKDIR /app
COPY package*.json ./
RUN npm ci
COPY . .
RUN npm run build

ARG NGINX_VERSION=1.28.0

FROM nginx:${NGINX_VERSION}-alpine

COPY ./docker/nginx/nginx.conf /etc/nginx/nginx.conf
COPY --from=build /app/dist/browser /usr/share/nginx/html
