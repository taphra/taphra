# Load generator: wrk from Alpine, with a Lua hook that prints the summary
# as one JSON line so results are kept raw and parsed without scraping text.
FROM alpine:3.22
RUN apk add --no-cache wrk curl \
    && apk list --installed wrk | cut -d' ' -f1 > /bench-wrk-version
COPY report.lua /bench/report.lua
ENTRYPOINT ["wrk"]
