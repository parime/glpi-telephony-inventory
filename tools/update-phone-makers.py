#!/usr/bin/env python3
"""Régénère data/phone-makers.json depuis les fichiers publics du registre de l'IEEE (#49).

Télécharger d'abord les trois fichiers (rien n'est téléchargé par le plugin ni par ce script) :
  https://standards-oui.ieee.org/oui/oui.csv      blocs MA-L (24 bits)
  https://standards-oui.ieee.org/oui28/mam.csv    blocs MA-M (28 bits)
  https://standards-oui.ieee.org/oui36/oui36.csv  blocs MA-S (36 bits)

Usage : python3 tools/update-phone-makers.py <AAAA-MM-JJ du registre> oui.csv mam.csv oui36.csv

Un préfixe n'est retenu que si l'organisation inscrite au registre est, à la lettre, l'une de celles
de MAKERS : aucun préfixe n'est saisi à la main. « generalist » : le fabricant vend aussi d'autres
équipements réseau (commutateurs, bornes Wi-Fi, passerelles...) sous les mêmes préfixes.
"""
import csv
import json
import pathlib
import sys

MAKERS = [
    ("yealink", "Yealink", False, ["XIAMEN YEALINK NETWORK TECHNOLOGY CO.,LTD", "YEALINK(XIAMEN) NETWORK TECHNOLOGY CO.,LTD."]),
    ("poly", "Poly", False, ["Poly", "Polycom"]),
    ("snom", "Snom", False, ["snom technology GmbH"]),
    ("fanvil", "Fanvil", False, ["Fanvil Technology Co., Ltd."]),
    ("mitel", "Mitel", False, ["Mitel Corporation", "MITEL CORPORATION", "Mitel Networks Corporation", "Aastra Telecom", "ShoreTel, Inc"]),
    ("gigaset", "Gigaset", False, ["Gigaset Communications GmbH", "Gigaset Technologies GmbH"]),
    ("spectralink", "Spectralink", False, ["Spectralink, Inc", "KIRK telecom A/S"]),
    ("unify", "Unify", False, ["Unify Software and Solutions GmbH & Co. KG"]),
    ("grandstream", "Grandstream", True, ["Grandstream Networks Inc", "Grandstream Networks, Inc."]),
    ("ale", "Alcatel-Lucent Enterprise", True, ["Alcatel-Lucent Enterprise", "ALE International"]),
    ("avaya", "Avaya", True, ["Avaya Inc", "Avaya LLC", "Avaya ECS Ltd"]),
    ("cisco", "Cisco", True, ["Cisco Systems, Inc", "Cisco Systems Inc"]),
]


def main() -> int:
    date, *files = sys.argv[1:]
    by_organization: dict[str, set[str]] = {}
    for name in files:
        with open(name, encoding="utf-8", newline="") as handle:
            for row in csv.DictReader(handle):
                by_organization.setdefault(row["Organization Name"].strip(), set()).add(row["Assignment"].strip().upper())
    makers = []
    for key, name, generalist, organizations in MAKERS:
        missing = [o for o in organizations if o not in by_organization]
        if missing:
            print(f"organisation absente du registre : {missing}", file=sys.stderr)
            return 1
        prefixes = sorted(set().union(*(by_organization[o] for o in organizations)))
        makers.append({
            "key": key, "name": name, "generalist": generalist,
            "organizations": organizations, "prefixes": prefixes,
        })
        print(f"{name} : {len(prefixes)}")
    content = {
        "source": "IEEE Registration Authority, public listing (MA-L, MA-M, MA-S)",
        "url": "https://standards-oui.ieee.org/",
        "date": date,
        "makers": makers,
    }
    target = pathlib.Path(__file__).resolve().parent.parent / "data" / "phone-makers.json"
    # Un fabricant par ligne de préfixes : une mise à jour du registre se relit dans un diff.
    text = json.dumps(content, indent=2, ensure_ascii=False)
    for maker in makers:
        text = text.replace(
            json.dumps(maker["prefixes"], indent=2).replace("\n", "\n      "),
            json.dumps(maker["prefixes"]),
        )
    target.write_text(text + "\n", encoding="utf-8", newline="\n")
    return 0


if __name__ == "__main__":
    sys.exit(main())
