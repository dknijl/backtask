# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

"""Send one synthetic issue to the loopback SMTP fixture. Read credentials only from stdin."""
from email.message import EmailMessage
from email.policy import SMTP
import json
import smtplib
import sys

data=json.load(sys.stdin)
message=EmailMessage(policy=SMTP)
message["From"]=data.get("from_header",data["sender"])
message["To"]=data["address"]
message["Subject"]="メールで届いた更新依頼"
message["Message-ID"]="<browser-integration@example.test>"
message.set_content("送信者が記入した内容です。")
message.add_attachment("合成資料".encode(),maintype="application",subtype="octet-stream",filename="手順.txt")
with smtplib.SMTP("127.0.0.1",int(data["port"]),timeout=10) as smtp:
    try:
        smtp.login(data["sender"],data["token"])
        code,reply=smtp.mail(data["sender"])
        if code==250:
            code,reply=smtp.rcpt(data["address"])
        if code==250:
            code,reply=smtp.data(message.as_bytes())
    except smtplib.SMTPResponseException as e:
        code,reply=e.smtp_code,e.smtp_error
    print(code,reply.decode())
