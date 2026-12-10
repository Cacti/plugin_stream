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
# Rebuilds the Device Template files templates/cacti_host_template_*.xml, one
# per Device Template with all its dependencies as Cacti exports them, and the
# Stream data query files in resource/stream_queries/.
#
# CACTI_DIR must be a Cacti 1.2.32 installation with a scratch database (the
# templates are imported into it), whose plugins/stream directory holds a copy
# of this plugin so the data query paths resolve.  The device templates are
# imported, exported with Cacti's own export code, and each exported file is
# imported once more on its own to prove it is complete and stable.
#
# Usage: contrib/templates/build_templates.sh CACTI_DIR
#
# The build stops when a hash of the shipped templates would be lost; set
# ALLOW_REMOVED=1 only when objects were removed on purpose.

set -euo pipefail

CACTI_DIR=${1:?usage: build_templates.sh CACTI_DIR}
PLUGIN_DIR=$(cd "$(dirname "$0")/../.." && pwd)
BUILD_DIR=$(mktemp -d)

trap 'rm -rf "$BUILD_DIR"' EXIT

ALLOW=()

if [ "${ALLOW_REMOVED:-}" = 1 ]; then
	ALLOW=(--allow-removed)
fi

python3 "$PLUGIN_DIR/contrib/templates/build_templates.py" ${ALLOW[@]+"${ALLOW[@]}"} "$BUILD_DIR"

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

# Cacti 1.2.x's cacti.sql ships data_input_data rows of data templates it does not ship.  New data
# templates that reuse those ids would inherit them and export a reference to the SNMP IP Address field.
# A row whose field belongs to another data input method than its data template's is such a leftover.
php -r 'chdir($argv[1]); include("include/cli_check.php");
	db_execute("DELETE did FROM data_input_data AS did LEFT JOIN data_template_data AS dtd ON dtd.id = did.data_template_data_id WHERE dtd.id IS NULL");
	db_execute("DELETE did FROM data_input_data AS did INNER JOIN data_template_data AS dtd ON dtd.id = did.data_template_data_id INNER JOIN data_input_fields AS dif ON dif.id = did.data_input_field_id WHERE dif.data_input_id != dtd.data_input_id");' "$CACTI_DIR"

php cli/import_template.php --profile-id="$PROFILE_ID" --filename="$BUILD_DIR/stream_device_templates.import.xml" > "$BUILD_DIR/import.log"

if grep -q '\[fail\]' "$BUILD_DIR/import.log"; then
	grep '\[fail\]' "$BUILD_DIR/import.log" >&2
	exit 1
fi

mkdir -p "$BUILD_DIR/templates"

php "$PLUGIN_DIR/contrib/templates/export_templates.php" "$BUILD_DIR/stream_device_templates.import.xml" "$BUILD_DIR/templates"

# Importing an exported file twice must leave every object unchanged the second time
for file in "$BUILD_DIR"/templates/*.xml; do
	php cli/import_template.php --profile-id="$PROFILE_ID" --filename="$file" > /dev/null
	php cli/import_template.php --profile-id="$PROFILE_ID" --filename="$file" > "$BUILD_DIR/reimport.log"

	if grep -E '\[(new|updated|fail)\]' "$BUILD_DIR/reimport.log" >&2; then
		echo "build_templates.sh: $(basename "$file") does not import unchanged" >&2
		exit 1
	fi

	php "$PLUGIN_DIR/contrib/templates/export_templates.php" --verify "$file"
done

rm -f "$PLUGIN_DIR"/templates/*.xml
cp "$BUILD_DIR"/templates/*.xml "$PLUGIN_DIR/templates/"

echo "templates/cacti_host_template_*.xml rebuilt"
