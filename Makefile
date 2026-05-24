PHP_TARGET ?= 5.6
SRC := $(wildcard src/*.php)
OUT := mcp.php

$(OUT): $(SRC) build/build.py
	python3 build/build.py --src src --out $(OUT) --php-target $(PHP_TARGET)

.PHONY: build minify lint clean

build: $(OUT)

minify: $(SRC) build/build.py
	python3 build/build.py --src src --out $(OUT) --php-target $(PHP_TARGET) --minify

lint: $(OUT)
	php -l $(OUT)

clean:
	rm -f $(OUT)
