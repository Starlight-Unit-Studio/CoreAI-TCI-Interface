FROM docker:27-cli AS dockercli
FROM python:3.12-slim-bookworm

COPY --from=dockercli /usr/local/bin/docker /usr/local/bin/docker
COPY --from=dockercli /usr/local/libexec/docker/cli-plugins/ /usr/local/libexec/docker/cli-plugins/
COPY tools/requirements-origin.txt /tmp/requirements-origin.txt
RUN pip install --no-cache-dir --only-binary=:all: pymysql==1.1.2 -r /tmp/requirements-origin.txt \
    && rm /tmp/requirements-origin.txt
ENV COREUI_ORIGIN_PYTHON=/usr/local/bin/python3

COPY docker/pyworker/entrypoint.sh /usr/local/bin/ember-coreui-pyworker
RUN chmod 0755 /usr/local/bin/ember-coreui-pyworker

ENTRYPOINT ["/usr/local/bin/ember-coreui-pyworker"]
