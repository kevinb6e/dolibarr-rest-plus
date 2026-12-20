#!/bin/bash
# Integration test runner for dolibarr-rest-plus (ticket #12).
#
# Starts a real Dolibarr instance with docker compose, waits for the auto
# install, runs test/docker/setup.php inside the web container, then runs
# the hurl suite under test/hurl/api/restplus/ against the live API.
#
# Usage:
#   test/docker/run.sh [image]
#
# Arguments and environment:
#   image           Dolibarr image to test. Default: $DOLI_IMAGE or
#                   dolibarr/dolibarr:20.0.4-php8.2
#   DOLI_HTTP_PORT  Host port published for the web container. Default 8080.
#   KEEP            Set to 1 to keep the containers running after the run.
#
# Examples:
#   test/docker/run.sh
#   test/docker/run.sh dolibarr/dolibarr:24.0.4-php8.5
#   DOLI_HTTP_PORT=8090 KEEP=1 test/docker/run.sh dolibarr/dolibarr:develop

set -euo pipefail

MYDIR=$(dirname "$(realpath "$0")")
REPOROOT=$(realpath "${MYDIR}/../..")

IMAGE="${1:-${DOLI_IMAGE:-dolibarr/dolibarr:20.0.4-php8.2}}"
PORT="${DOLI_HTTP_PORT:-8080}"
HOSTNP="localhost:${PORT}"

# One compose project per image so several versions can run side by side.
PROJECT="restplus-it-$(echo "${IMAGE}" | tr '/:.' '---' | tr 'A-Z' 'a-z')"

cd "${MYDIR}"

export DOLI_IMAGE="${IMAGE}"
export MODULE_DIR="${REPOROOT}"
export DOLI_HTTP_PORT="${PORT}"
export DOLI_URL_ROOT="http://localhost:${PORT}"

cleanup() {
	if [[ "${KEEP:-0}" == "1" ]]; then
		echo "[run] KEEP=1, leaving project ${PROJECT} running on http://${HOSTNP}"
	else
		docker compose -p "${PROJECT}" down -v --remove-orphans >/dev/null 2>&1 || true
	fi
}
trap cleanup EXIT

echo "[run] image=${IMAGE} port=${PORT} project=${PROJECT}"

# Start from a clean slate so every run tests a fresh install.
docker compose -p "${PROJECT}" down -v --remove-orphans >/dev/null 2>&1 || true
docker compose -p "${PROJECT}" up -d

echo "[run] waiting for the Dolibarr auto install to finish"
READY=0
for _ in $(seq 1 90); do
	if docker compose -p "${PROJECT}" exec -T web test -f /var/www/documents/install.lock 2>/dev/null; then
		CODE=$(curl -s -o /dev/null -w '%{http_code}' "http://${HOSTNP}/index.php" || true)
		if [[ "${CODE}" == "200" ]]; then
			READY=1
			break
		fi
	fi
	sleep 2
done
if [[ "${READY}" != "1" ]]; then
	echo "[run] ERROR: Dolibarr did not finish installing in time" >&2
	docker compose -p "${PROJECT}" logs --tail=50 web >&2 || true
	exit 1
fi

echo "[run] instance is up, running setup.php"
SETUP_OUTPUT=$(docker compose -p "${PROJECT}" exec -T -u www-data web \
	php /var/www/html/custom/restplus/test/docker/setup.php)
echo "${SETUP_OUTPUT}" | grep -E '^(DOLAPIKEY|DOLAPIKEY_RESTRICTED|SOCID|INVOICEID|CREDITNOTEID|PAYABLEAID|PAYABLEBID|SPLITPAYMENTID|PAYMENTMODEID)=' || {
	echo "[run] ERROR: setup.php did not return its variables" >&2
	exit 1
}
DOLAPIKEY=$(echo "${SETUP_OUTPUT}" | grep '^DOLAPIKEY=' | cut -d= -f2)
DOLAPIKEY_RESTRICTED=$(echo "${SETUP_OUTPUT}" | grep '^DOLAPIKEY_RESTRICTED=' | cut -d= -f2)
SOCID=$(echo "${SETUP_OUTPUT}" | grep '^SOCID=' | cut -d= -f2)
INVOICEID=$(echo "${SETUP_OUTPUT}" | grep '^INVOICEID=' | cut -d= -f2)
CREDITNOTEID=$(echo "${SETUP_OUTPUT}" | grep '^CREDITNOTEID=' | cut -d= -f2)
PAYABLEAID=$(echo "${SETUP_OUTPUT}" | grep '^PAYABLEAID=' | cut -d= -f2)
PAYABLEBID=$(echo "${SETUP_OUTPUT}" | grep '^PAYABLEBID=' | cut -d= -f2)
SPLITPAYMENTID=$(echo "${SETUP_OUTPUT}" | grep '^SPLITPAYMENTID=' | cut -d= -f2)
PAYMENTMODEID=$(echo "${SETUP_OUTPUT}" | grep '^PAYMENTMODEID=' | cut -d= -f2)

echo "[run] running hurl suite against http://${HOSTNP}"
cd "${REPOROOT}"
# A per run id keeps idempotency keys unique across local reruns on a
# kept instance, where a reused key would replay instead of create.
RUNID=$(date +%s)
hurl --test \
	--variable "hostnport=${HOSTNP}" \
	--variable "dolapikey=${DOLAPIKEY}" \
	--variable "dolapikey_restricted=${DOLAPIKEY_RESTRICTED}" \
	--variable "socid=${SOCID}" \
	--variable "invoiceid=${INVOICEID}" \
	--variable "creditnoteid=${CREDITNOTEID}" \
	--variable "payablea=${PAYABLEAID}" \
	--variable "payableb=${PAYABLEBID}" \
	--variable "splitpaymentid=${SPLITPAYMENTID}" \
	--variable "paymentmodeid=${PAYMENTMODEID}" \
	--variable "runid=${RUNID}" \
	test/hurl/api/restplus/*.hurl

# The last payment the suite creates is the POST /payments call of
# 16_payments.hurl on invoice B for 1000 minor units. Its payment.created
# event must carry the allocation, read back from the queue table.
echo "[run] verifying the payment.created webhook payload carries allocations"
docker compose -p "${PROJECT}" exec -T -u www-data web \
	php /var/www/html/custom/restplus/test/docker/verify_payment_event.php "${PAYABLEBID}" 1000

echo "[run] SUCCESS: hurl suite passed on ${IMAGE}"
