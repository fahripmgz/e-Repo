# ClamAV resmi (clamd + freshclam dalam satu container) dengan pengaturan untuk E-Drive.
# Varian Debian dipakai karena multi-arsitektur: jalan di server Intel/AMD (amd64)
# maupun Apple Silicon / server ARM (arm64). Image clamav/clamav (Alpine) hanya amd64.
FROM clamav/clamav-debian:1.5

# - ConcurrentDatabaseReload no: saat update database harian, database lama dilepas dulu
#   sebelum yang baru dimuat. RAM puncak ~1,2 GB alih-alih ~2,4 GB; scan tertahan sebentar.
# - Batas ukuran disamakan dengan batas upload server (UPLOAD_HARD_LIMIT_MB, bawaan 500 MB),
#   supaya file besar benar-benar discan, bukan dilewati.
RUN set -e; \
    test -f /etc/clamav/clamd.conf; \
    for opt in ConcurrentDatabaseReload StreamMaxLength MaxFileSize MaxScanSize; do \
        sed -i "/^#\?[[:space:]]*$opt[[:space:]]/d" /etc/clamav/clamd.conf; \
    done; \
    printf '%s\n' \
        'ConcurrentDatabaseReload no' \
        'StreamMaxLength 520M' \
        'MaxFileSize 520M' \
        'MaxScanSize 1024M' >> /etc/clamav/clamd.conf
