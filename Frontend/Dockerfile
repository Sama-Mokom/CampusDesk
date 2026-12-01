FROM node:26-alpine@sha256:0b8e30cad39525bc7475b098af04fae90f37a981945a51bc129288087ec9129f AS build

WORKDIR /app

COPY package.json package-lock.json ./

RUN npm ci

COPY . .

ARG VITE_API_URL=/api
ARG VITE_APP_BUILD_SHA=unknown
ENV VITE_API_URL=${VITE_API_URL}
ENV VITE_APP_BUILD_SHA=${VITE_APP_BUILD_SHA}

RUN npm run build

FROM nginx:alpine@sha256:7fc0fb4af7bf006aeb31aea88069976060f8f0a0a86b667126742cc17f4e31ae

ARG APP_BUILD_SHA=unknown
ENV APP_BUILD_SHA=${APP_BUILD_SHA}

# Pin the Alpine revision that carries the libxml2 fixes the scan reports
# (CVE-2026-11979 and five others, fixed in 2.13.9-r4/r5). nginx already depends
# on libxml2, so this upgrades it in the same layer. Remove the pin once
# nginx:alpine ships the fixed revision; it fails loudly if Alpine prunes r5.
RUN apk add --no-cache jq "libxml2=2.13.9-r5"

COPY --from=build /app/dist /usr/share/nginx/html

COPY docker/nginx.conf /etc/nginx/conf.d/default.conf

COPY --chmod=0755 docker/40-generate-config.sh /docker-entrypoint.d/40-generate-config.sh

EXPOSE 80
