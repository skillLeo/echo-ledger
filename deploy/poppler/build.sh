#!/bin/sh
# Builds poppler's pdftotext, pdftoppm, pdftohtml and pdfinfo as they are released, no line changed, as programs that need no
# library of the server (static, x86_64), for docs/DEPLOY_VPS.md "Software". Run as root in the image sources.env names;
# .github/workflows/poppler-static.yml does it:
#   docker run --rm -v "$PWD/deploy/poppler:/src:ro" -v "$PWD/out:/out" "$BUILD_IMAGE" sh /src/build.sh /out
# It writes <out>/poppler-<version>-x86_64/ (the programs, the fonts pdftoppm draws with when a PDF brings none, their
# list, the licences) and the same as a .tar.gz.
set -eu
here=$(cd "$(dirname "$0")" && pwd)
. "$here/sources.env"
out=${1:?"where to write"}
name="poppler-$POPPLER_VERSION-$(uname -m)"
work=$(mktemp -d)

apk add --no-cache build-base cmake samurai pkgconf curl tar xz boost-dev \
  freetype-dev freetype-static fontconfig-dev fontconfig-static expat-dev expat-static libpng-dev libpng-static \
  zlib-dev zlib-static bzip2-dev bzip2-static brotli-dev brotli-static libjpeg-turbo-dev libjpeg-turbo-static \
  font-liberation font-noto-arabic

fetch() { # <address> <checksum> <file>
  curl -fsSL --retry 3 -o "$3" "$1"
  echo "$2  $3" | sha256sum -c -
}
fetch "$POPPLER_URL" "$POPPLER_SHA256" "$work/poppler.tar.xz"
fetch "$OPENJPEG_URL" "$OPENJPEG_SHA256" "$work/openjpeg.tar.gz"
mkdir "$work/poppler" "$work/openjpeg"
tar -xJf "$work/poppler.tar.xz" -C "$work/poppler" --strip-components=1
tar -xzf "$work/openjpeg.tar.gz" -C "$work/openjpeg" --strip-components=1

# Only the static libraries are left to find (the shared ones' links go, the libraries themselves stay for the tools).
for lib in freetype fontconfig expat png png16 z bz2 brotlidec brotlicommon brotlienc jpeg; do
  if [ -e "/usr/lib/lib$lib.a" ]; then rm -f "/usr/lib/lib$lib.so"; fi
done
# Files from strangers: the checks the compiler can add, and addresses that change with each run.
flags="-O2 -fPIE -fstack-protector-strong -D_FORTIFY_SOURCE=2 -D_GLIBCXX_ASSERTIONS"

cmake -G Ninja -S "$work/openjpeg" -B "$work/openjpeg/build" -DCMAKE_BUILD_TYPE=Release -DCMAKE_INSTALL_PREFIX=/usr/local \
  -DCMAKE_C_FLAGS="$flags" -DBUILD_SHARED_LIBS=OFF -DBUILD_STATIC_LIBS=ON -DBUILD_CODEC=OFF
cmake --build "$work/openjpeg/build" --target install

cmake -G Ninja -S "$work/poppler" -B "$work/poppler/build" -DCMAKE_BUILD_TYPE=Release -DCMAKE_PREFIX_PATH=/usr/local \
  -DCMAKE_C_FLAGS="$flags" -DCMAKE_CXX_FLAGS="$flags" -DCMAKE_EXE_LINKER_FLAGS="-static-pie -Wl,-z,relro,-z,now" \
  -DCMAKE_CXX_STANDARD_LIBRARIES="-Wl,--start-group -lfontconfig -lfreetype -lexpat -lpng16 -lbz2 -lbrotlidec -lbrotlicommon -lz -Wl,--end-group" \
  -DBUILD_SHARED_LIBS=OFF -DFONT_CONFIGURATION=fontconfig -DENABLE_UTILS=ON -DENABLE_BOOST=ON \
  -DENABLE_LIBOPENJPEG=ON -DENABLE_LIBJPEG=ON -DENABLE_BROTLI=ON \
  -DENABLE_CPP=OFF -DENABLE_GLIB=OFF -DENABLE_GOBJECT_INTROSPECTION=OFF -DENABLE_QT5=OFF -DENABLE_QT6=OFF \
  -DENABLE_LCMS=OFF -DENABLE_LIBCURL=OFF -DENABLE_LIBTIFF=OFF -DENABLE_NSS3=OFF -DENABLE_GPGME=OFF -DENABLE_HARFBUZZ=OFF \
  -DBUILD_MANUAL_TESTS=OFF -DRUN_GPERF_IF_PRESENT=OFF
cmake --build "$work/poppler/build" --target pdftotext pdftoppm pdftohtml pdfinfo

rm -rf "${out:?}/$name"
mkdir -p "$out/$name/bin" "$out/$name/fonts" "$out/$name/licences"
for program in pdftotext pdftoppm pdftohtml pdfinfo; do
  strip -o "$out/$name/bin/$program" "$work/poppler/build/utils/$program"
  # A program that still asks for a library would not start on the server.
  if readelf -d "$out/$name/bin/$program" | grep -q NEEDED; then echo "$program is not static" >&2; exit 1; fi
  "$out/$name/bin/$program" -v
done
find /usr/share/fonts -name 'Liberation*.ttf' -exec cp {} "$out/$name/fonts/" \;
find /usr/share/fonts -name 'NotoNaskhArabic*.ttf' -exec cp {} "$out/$name/fonts/" \;
cp "$here/fonts.conf" "$out/$name/fonts.conf"
cp "$work/poppler/COPYING" "$out/$name/licences/poppler-COPYING"
cp "$work/openjpeg/LICENSE" "$out/$name/licences/openjpeg-LICENSE"
cp "$here/sources.env" "$out/$name/sources.env"
apk info -v 2>/dev/null | grep -E '^(freetype|fontconfig|expat|libexpat|libpng|zlib|libbz2|bzip2|brotli|libjpeg-turbo|musl|gcc|font-)' | sort > "$out/$name/packages.txt"
(cd "$out/$name" && find bin fonts -type f | sort | xargs sha256sum > SHA256SUMS)
tar -C "$out" --owner=0 --group=0 -czf "$out/$name.tar.gz" "$name"
(cd "$out" && sha256sum "$name.tar.gz" > "$name.tar.gz.sha256")
rm -rf "$work"
