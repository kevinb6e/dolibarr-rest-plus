# test/hurl/api/dolibridge/10_documents_download.hurl
# GET tests for the Dolibridge raw document download endpoint.
# Preconditions: the dolibridge module is deployed and enabled, and the
#   runner supplies hostnport and dolapikey variables.
# Run with:
#   hurl --variable hostnport=127.0.0.1:8080 --variable dolapikey=<key> \
#     --test test/hurl/api/dolibridge/10_documents_download.hurl
#
# STATUS: NOT RUN. No live Dolibarr instance was available when this file
#   was written. The 400 pins follow directly from the endpoint code. The
#   traversal pin asserts a 4xx range only, because the core access lookup
#   cleans dot segments before the status is decided, so the exact status
#   depends on the modulepart branch. 404 and 200 pins are deliberately
#   absent until someone confirms them against a live instance.

# Missing modulepart is rejected before any access check runs.
GET http://{{hostnport}}/api/index.php/dolibridge/v1/documents/download?original_file=FA2026-0042/FA2026-0042.pdf
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "bad value for parameter modulepart"
body not contains "xdebug-error"
body not contains "Warning:"
body not contains "Notice:"

# Missing original_file is rejected before any access check runs.
GET http://{{hostnport}}/api/index.php/dolibridge/v1/documents/download?modulepart=facture
DOLAPIKEY: {{dolapikey}}
HTTP 400
[Asserts]
body contains "bad value for parameter original_file"
body not contains "xdebug-error"
body not contains "Warning:"
body not contains "Notice:"

# A traversal attempt must never leak file contents nor answer 2xx or 5xx.
GET http://{{hostnport}}/api/index.php/dolibridge/v1/documents/download?modulepart=facture&original_file=../../../conf/conf.php
DOLAPIKEY: {{dolapikey}}
HTTP *
[Asserts]
status >= 400
status < 500
body not contains "dolibarr_main_db_name"
body not contains "xdebug-error"

# TODO after first live run: pin 404 for a nonexistent file under a modulepart
#   the key can read, and pin 200 with Content-Type, Content-Disposition and
#   Content-Length headers plus raw body bytes for an uploaded fixture file.
