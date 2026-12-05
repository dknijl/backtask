FROM onlyoffice/documentserver:10.0.0@sha256:ca17889f10b11141cc6441836aebdd2835cf3e1b49681b2fd6e155c94b7850b3

RUN apt-get update \
    && apt-get install -y --no-install-recommends fonts-noto-cjk python3-lxml \
    && rm -rf /var/lib/apt/lists/*

# DocumentServer normally generates its font tables during its writable first boot.
# The offline worker needs only the native converter tables before it starts read-only.
RUN dir=/var/www/onlyoffice/documentserver \
    && bin="$dir/server/FileConverter/bin" \
    && LD_LIBRARY_PATH="$bin" "$dir/server/tools/allfontsgen" \
        --input="$dir/core-fonts" --allfonts="$bin/AllFonts.js" \
        --selection="$bin/font_selection.bin" --use-system=true --use-system-user-fonts=false \
    && test -s "$bin/font_selection.bin" && test -s "$bin/AllFonts.js"
COPY worker.py docx_fonts.py /
ENTRYPOINT ["python3", "-B", "/worker.py"]
