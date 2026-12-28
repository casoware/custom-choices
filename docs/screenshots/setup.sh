#!/usr/bin/env bash
# Names, SKUs and prices that a reader understands, and a mug with its parts. Runs inside the store.
set -euo pipefail

product() {
	local id="$1"
	shift
	wp wc product update "$id" --user=admin "$@"
}
create() {
	wp wc product create --user=admin --type=simple "$@"
}
part='[{"key":"_cwchoice_sales_mode","value":"component_only"}]'

# The desk lamp of docs/first-configuration.md. The editor warns about a product without a weight.
product 100 --name='Desk Lamp' --slug=desk-lamp --sku=LAMP --weight=1200
wp wc product_variation update 100 101 --user=admin --sku=LAMP-BLK --regular_price=40.00 --sale_price=
wp wc product_variation update 100 102 --user=admin --sku=LAMP-BLU --regular_price=45.00 --sale_price=
product 600 --name='Long Arm' --slug=long-arm --sku=ARM-LONG --virtual=false --regular_price=9.00 --manage_stock=true --stock_quantity=12
product 601 --name='Touch Dimmer' --slug=touch-dimmer --sku=DIMMER --regular_price=12.00
product 602 --name='Engraving Setup' --slug=engraving-setup --sku=ENGRAVING --regular_price=5.00
product 300 --name='LED Bulb' --slug=led-bulb --sku=BULB --regular_price=8.00 --sale_price=

# The mug of docs/fields.md, which uses the engraving of the lamp, too.
create --name='Ceramic Mug' --slug=ceramic-mug --sku=MUG --regular_price=14.00 --weight=350
create --name='Bamboo Handle' --sku=HANDLE --regular_price=4.00 --catalog_visibility=hidden --meta_data="$part"
create --name='Cork Lid' --sku=LID --regular_price=3.00 --catalog_visibility=hidden --meta_data="$part"
create --name='Cork Coaster' --sku=COASTER --regular_price=6.00 --meta_data="${part/component_only/both}"
