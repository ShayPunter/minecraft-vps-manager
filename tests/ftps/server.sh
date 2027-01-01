#!/bin/sh
# A throwaway FTPS server for FtpsIntegrationTest (#7198), on 127.0.0.1 only.
# Usage: tests/ftps/server.sh <folder for the test CA> ; user mvm, password mvm-test, port 2121.
# Its certificate is for "localhost", so 127.0.0.1 is the wrong name for it.
set -eu
DIR="${1:?folder}"
mkdir -p "$DIR"
openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj '/CN=MVM test CA' \
    -keyout "$DIR/ca.key" -out "$DIR/ca.pem" 2>/dev/null
openssl req -newkey rsa:2048 -nodes -subj '/CN=localhost' -keyout "$DIR/server.key" -out "$DIR/server.csr" 2>/dev/null
printf 'subjectAltName=DNS:localhost\n' > "$DIR/san"
openssl x509 -req -days 2 -in "$DIR/server.csr" -CA "$DIR/ca.pem" -CAkey "$DIR/ca.key" -CAcreateserial \
    -extfile "$DIR/san" -out "$DIR/server.pem" 2>/dev/null
cat > "$DIR/vsftpd.conf" <<'CONF'
listen=YES
listen_port=2121
background=NO
seccomp_sandbox=NO
anonymous_enable=NO
local_enable=YES
write_enable=YES
local_umask=022
ssl_enable=YES
force_local_logins_ssl=YES
force_local_data_ssl=YES
ssl_ciphers=HIGH
require_ssl_reuse=NO
rsa_cert_file=/etc/vsftpd.pem
rsa_private_key_file=/etc/vsftpd.key
pasv_min_port=21100
pasv_max_port=21110
pasv_address=127.0.0.1
CONF
# alpine 3.22, pinned like the images in ci.yml.
docker run -d --rm --name mvm-ftps-test -p 127.0.0.1:2121:2121 -p 127.0.0.1:21100-21110:21100-21110 \
    alpine@sha256:49340b346798875b5592e5d420241f2f9cfba5f47e62ebb1446a1b34734e898f sleep 3600 >/dev/null
docker cp "$DIR/vsftpd.conf" mvm-ftps-test:/etc/vsftpd-test.conf >/dev/null
docker cp "$DIR/server.pem" mvm-ftps-test:/etc/vsftpd.pem >/dev/null
docker cp "$DIR/server.key" mvm-ftps-test:/etc/vsftpd.key >/dev/null
docker exec mvm-ftps-test sh -c 'apk add --no-cache vsftpd >/dev/null && adduser -D mvm && echo mvm:mvm-test | chpasswd 2>/dev/null && chown root:root /etc/vsftpd* && chmod 600 /etc/vsftpd.key'
docker exec -d mvm-ftps-test vsftpd /etc/vsftpd-test.conf
