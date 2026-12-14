#!/bin/sh
# RASMIFY_API_KEY=... ./curl.sh photo.png > photo.webp    (needs curl, jq and base64)
set -eu

api=https://getrasmify.com/wp-json/getrasmify/v1/api/v1
type=$(file --brief --mime-type "$1")

url=$(
  base64 < "$1" | tr -d '\n' |
    jq -Rs --arg type "$type" '{op: "webp", compact: 1, image: "data:\($type);base64,\(.)"}' |
    curl --fail-with-body -sS "$api/process-image" \
      -H "Authorization: Bearer $RASMIFY_API_KEY" \
      -H "Content-Type: application/json" \
      --data-binary @- |
    jq -r .output_url
)
curl -fsSL "$url"
