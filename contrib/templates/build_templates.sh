#!/bin/bash
# +-------------------------------------------------------------------------+
# | Copyright (C) 2004-2026 The Cacti Group                                 |
# |                                                                         |
# | This program is free software; you can redistribute it and/or           |
# | modify it under the terms of the GNU General Public License             |
# | as published by the Free Software Foundation; either version 2          |
# | of the License, or (at your option) any later version.                  |
# +-------------------------------------------------------------------------+
#
# Rebuilds templates/stream_device_templates.xml and the Stream data query
# files in templates/resource/stream_queries/.
#
# CACTI_DIR must be a Cacti 1.2.32 installation with a scratch database (the
# templates are imported into it), whose plugins/stream directory holds a copy
# of this plugin so the data query paths resolve.  The device templates are
# imported, exported with Cacti's own export code, and imported once more to
# prove the exported file is stable.
#
# Usage: contrib/templates/build_templates.sh CACTI_DIR

set -euo pipefail

CACTI_DIR=${1:?usage: build_templates.sh CACTI_DIR}
PLUGIN_DIR=$(cd "$(dirname "$0")/../.." && pwd)
BUILD_DIR=$(mktemp -d)

trap 'rm -rf "$BUILD_DIR"' EXIT

python3 "$PLUGIN_DIR/contrib/templates/build_templates.py" "$BUILD_DIR"

cd "$CACTI_DIR"

if ! grep -q '^1\.2\.3[0-9]' include/cacti_version; then
	echo "build_templates.sh: $CACTI_DIR is not Cacti 1.2.30 or later" >&2
	exit 1
fi

# Cacti gives imported Data Templates the Data Source Profile chosen at import time, not the one
# in the file, so import with the 1 Minute Collection profile the templates are designed for.
PROFILE_ID=$(php -r 'chdir($argv[1]); include("include/cli_check.php"); print db_fetch_cell("SELECT id FROM data_source_profiles WHERE hash = \"66d35da8f75c912ede3dbe901fedcae0\"");' "$CACTI_DIR")

if [ -z "$PROFILE_ID" ]; then
	echo "build_templates.sh: the 1 Minute Collection Data Source Profile is missing" >&2
	exit 1
fi

php cli/import_template.php --profile-id="$PROFILE_ID" --filename="$BUILD_DIR/stream_device_templates.import.xml" > "$BUILD_DIR/import.log"

if grep -q '\[fail\]' "$BUILD_DIR/import.log"; then
	grep '\[fail\]' "$BUILD_DIR/import.log" >&2
	exit 1
fi

php "$PLUGIN_DIR/contrib/templates/export_templates.php" "$BUILD_DIR/stream_device_templates.import.xml" "$BUILD_DIR/stream_device_templates.xml"

# Importing the exported file twice must leave every object unchanged the second time.  Cacti
# 1.2.x compares a Device Template with every Graph Template and Data Query in the file, so
# with several Device Templates in one file they always report "updated"; their associations
# are checked in the database instead.
php cli/import_template.php --profile-id="$PROFILE_ID" --filename="$BUILD_DIR/stream_device_templates.xml" > /dev/null
php cli/import_template.php --profile-id="$PROFILE_ID" --filename="$BUILD_DIR/stream_device_templates.xml" > "$BUILD_DIR/reimport.log"

if awk '/^Device Template/ { device = 1; next } /^[A-Z][A-Za-z ]+$/ { device = 0 } /\[(new|updated|fail)\]/ && !(device && /\[updated\]/) { print; bad = 1 } END { exit !bad }' "$BUILD_DIR/reimport.log" >&2; then
	echo "build_templates.sh: the exported templates do not import unchanged" >&2
	exit 1
fi

php "$PLUGIN_DIR/contrib/templates/export_templates.php" --verify "$BUILD_DIR/stream_device_templates.xml"

cp "$BUILD_DIR/stream_device_templates.xml" "$PLUGIN_DIR/templates/stream_device_templates.xml"

echo "templates/stream_device_templates.xml rebuilt"
