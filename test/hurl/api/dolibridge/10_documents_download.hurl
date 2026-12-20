# test/hurl/api/dolibridge/10_documents_download.hurl
# GET tests for the Dolibridge raw document download endpoint.
# Preconditions: the dolibridge module is deployed and enabled, and the
#   runner supplies hostnport and dolapikey variables. The harness setup
#   script drops a ci-fixture.txt file in the mycompany document area,
#   which core opens to any authenticated user.
# Run with (easiest through the harness):
#   test/docker/run.sh [dolibarr-image]
#
# STATUS: RUN IN CI. Verified live on Dolibarr 20.0.4 and 24.0.4 through
#   the docker harness of test/docker/. Every pin below was confirmed
#   against a real instance.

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

# A nonexistent file under a readable modulepart returns 404.
GET http://{{hostnport}}/api/index.php/dolibridge/v1/documents/download?modulepart=mycompany&original_file=nope.txt
DOLAPIKEY: {{dolapikey}}
HTTP 404
[Asserts]
body contains "not found"
body not contains "xdebug-error"

# A real file comes back as raw bytes with proper headers, no base64
# envelope. The fixture content is 31 bytes including the trailing
# newline.
GET http://{{hostnport}}/api/index.php/dolibridge/v1/documents/download?modulepart=mycompany&original_file=ci-fixture.txt
DOLAPIKEY: {{dolapikey}}
HTTP 200
[Asserts]
header "Content-Type" contains "text/plain"
header "Content-Disposition" == "attachment; filename=\"ci-fixture.txt\""
header "Content-Length" == "31"
body contains "dolibridge ci download fixture"
body not contains "base64"
body not contains "xdebug-error"
