#!/bin/sh
# Rebuild the interface after changing files in ui/. Needs Node.js: npm i react react-dom esbuild
cd "$(dirname "$0")" && npx esbuild main.jsx --bundle --minify --legal-comments=linked --define:process.env.NODE_ENV='"production"' --outfile=../public/assets/app.js
