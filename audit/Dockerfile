FROM python:3.12-slim
RUN pip install --no-cache-dir --only-binary=:all: shapely==2.1.2 numpy==2.2.6
WORKDIR /repo
ENTRYPOINT ["python", "-I", "audit/fixtures.py"]
