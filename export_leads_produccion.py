"""
Descarga todos los Leads de produccion (crm.acoficum.org) via la API de
reportes de Krayin y los guarda en JSON local, mas un set de bitrix_deal_id
para comparar rapido contra Excels nuevos.

Uso:
    KRAYIN_API_TOKEN="2|xxxxx" python3 export_leads_produccion.py

El token se genera en el servidor (no se guarda en este archivo):
    ssh acoficum-crm@46.202.92.208
    cd ~/htdocs/crm.acoficum.org
    php artisan crm:api-token directorti@acoficum.org --name=export-comparacion

Salidas:
    leads_produccion.json          -> dump completo de cada lead
    bitrix_ids_en_produccion.json  -> solo los bitrix_deal_id ya migrados
"""
import json
import os
import sys
import time
import urllib.request

BASE_URL = "https://crm.acoficum.org/api/reports/leads"
PER_PAGE = 200


def main():
    token = os.environ.get("KRAYIN_API_TOKEN")
    if not token:
        print("Falta el token. Corre: KRAYIN_API_TOKEN=\"2|...\" python3 export_leads_produccion.py")
        sys.exit(1)

    all_leads = []
    page = 1

    while True:
        url = f"{BASE_URL}?per_page={PER_PAGE}&page={page}"
        req = urllib.request.Request(url, headers={
            "Authorization": f"Bearer {token}",
            "Accept": "application/json",
        })

        with urllib.request.urlopen(req, timeout=30) as resp:
            payload = json.loads(resp.read().decode("utf-8"))

        data = payload.get("data", [])
        all_leads.extend(data)

        meta = payload.get("meta", {})
        last_page = meta.get("last_page", page)
        print(f"pagina {page}/{last_page} - {len(data)} leads (acumulado: {len(all_leads)})")

        if page >= last_page or not data:
            break

        page += 1
        time.sleep(0.3)

    with open("leads_produccion.json", "w", encoding="utf-8") as f:
        json.dump(all_leads, f, ensure_ascii=False)

    ids = set()
    for lead in all_leads:
        bid = (lead.get("custom_fields") or {}).get("bitrix_deal_id")
        if bid:
            ids.add(str(bid).strip())

    with open("bitrix_ids_en_produccion.json", "w", encoding="utf-8") as f:
        json.dump(sorted(ids), f)

    print(f"\nTOTAL leads: {len(all_leads)}")
    print(f"Con bitrix_deal_id: {len(ids)}")
    print("Guardado: leads_produccion.json, bitrix_ids_en_produccion.json")


if __name__ == "__main__":
    main()
