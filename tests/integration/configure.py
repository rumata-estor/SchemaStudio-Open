import secrets
import sys
import xml.etree.ElementTree as ET
from pathlib import Path

root = Path(sys.argv[1]).resolve()
xml = ET.parse(root / "setup/config.dist.new.xml")
values = dict(database_server="127.0.0.1", database="modx", database_user="tester",
              database_password="disposable", cmsadmin="admin",
              cmspassword=secrets.token_hex(20), cmsadminemail="test@example.org",
              core_path=f"{root}/core/", context_mgr_path=f"{root}/manager/",
              context_connectors_path=f"{root}/connectors/", context_web_path=f"{root}/",
              context_mgr_url="/manager/", context_connectors_url="/connectors/",
              context_web_url="/", remove_setup_directory="0")
for key, value in values.items():
    xml.find(key).text = value
xml.write(root / "setup/config.xml", encoding="utf-8", xml_declaration=True)
