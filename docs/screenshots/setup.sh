#!/usr/bin/env bash
# Names that a reader understands. Runs inside the store.
set -euo pipefail

wp option update blogname 'Demo Store'
product() { wp wc product update "$1" --user=admin --name="$2" --slug="$3"; }
product 100 'Patch Cable' patch-cable
# The editor warns about a product that a carrier would get without a weight.
wp wc product update 100 --user=admin --weight=400
product 300 'Right-Angle Adapter' right-angle-adapter
product 600 'Extra Length' extra-length
product 601 'Protective Sleeve' protective-sleeve
product 602 'Label Printing' label-printing
