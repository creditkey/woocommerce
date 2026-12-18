FROM mcr.microsoft.com/playwright:v1.55.0-noble

WORKDIR /opt/ck-browser
COPY package.json package-lock.json ./
RUN npm ci --ignore-scripts --no-audit --no-fund
