#!/usr/bin/env python3
"""Seed and inspect the disposable PyMap mailbox used by the live suite."""

import argparse
import datetime
import email.message
import email.parser
import email.policy
import email.utils
import imaplib
import json
import re

USER = 'audit@example.test'
PASSWORD = 'auditpass'
MALICIOUS_FOLDER = 'Audit <img src=x onerror=window.auditFolderXss=1>'
FOLDERS = {
    'INBOX': ['Zulu', 'Alpha', 'Bravo', 'Charlie', 'Delta', 'Echo', 'Foxtrot', 'Golf', 'Hotel', 'India', 'Juliet', 'Kilo'],
    'Archive': ['Lima', 'Mike', 'November', 'Oscar', 'Papa', 'Quebec', 'Romeo', 'Sierra', 'Tango', 'Uniform', 'Victor', 'Whiskey'],
    'Drafts': ['Draft Alpha', 'Draft Bravo'],
    'Sent': [],
    'Trash': [],
    'Junk': [],
    'Spam': [],
}
ACTIONS = {
    'Action move probe': 'action-move',
    'Action delete probe': 'action-delete',
    'Action reply probe': 'action-reply',
}


def mailbox(name):
    return '"' + name.replace('\\', '\\\\').replace('"', '\\"') + '"'


def connect(port):
    client = imaplib.IMAP4('127.0.0.1', port)
    status, response = client.login(USER, PASSWORD)
    if status != 'OK':
        raise RuntimeError(f'IMAP login failed: {response!r}')
    return client


def append(client, folder, subject, identifier, index=0, flags=None, body=None, extra_subject=None, sender=None, attachment=False, date=None):
    message = email.message.EmailMessage()
    message['From'] = sender or ('Zed Sender' if index % 2 else 'Amy Sender') + ' <sender@example.test>'
    message['To'] = USER
    message['Subject'] = subject
    if extra_subject is not None:
        message.set_raw('Subject', extra_subject)
    message['Date'] = email.utils.format_datetime(date or (datetime.datetime(2026, 12, 1, 12, tzinfo=datetime.timezone.utc) + datetime.timedelta(days=index)))
    message['Message-ID'] = f'<{identifier}@example.test>'
    message.set_content(body or f'Audit message {subject} from {folder}. The content includes searchable auditmail.')
    if attachment:
        message.add_attachment(b'attachment probe', maintype='application', subtype='octet-stream', filename='probe.bin')
    status, response = client.append(mailbox(folder), flags, date, message.as_bytes())
    if status != 'OK':
        raise RuntimeError(f'Could not append {subject!r} to {folder!r}: {response!r}')


def seed(client):
    for folder, subjects in FOLDERS.items():
        if folder != 'INBOX':
            status, response = client.create(mailbox(folder))
            if status != 'OK':
                raise RuntimeError(f'Could not create {folder!r}: {response!r}')
            status, response = client.subscribe(mailbox(folder))
            if status != 'OK':
                raise RuntimeError(f'Could not subscribe to {folder!r}: {response!r}')
        for index, subject in enumerate(subjects):
            flags = '(\\Draft)' if folder == 'Drafts' else '(\\Seen)' if index % 2 else None
            append(client, folder, f'{subject} auditmail', f'{folder.lower()}-{index}', index, flags)

    for index, (subject, identifier) in enumerate(ACTIONS.items()):
        append(client, 'INBOX', subject, identifier, index + 20, body=f'Disposable native-action fixture: {subject}.')

    subject_probes = [
        ('eBay: order confirmation', 'subject-both', 'A subject search probe.'),
        ('Order update from eBay', 'subject-reversed', 'A subject search probe.'),
        ('eBay shipment', 'subject-ebay', 'A subject search probe.'),
        ('Order confirmation', 'subject-order', 'A subject search probe.'),
        ('Body only probe', 'subject-body', 'The words ebay and order occur only in the body.'),
    ]
    for index, (subject, identifier, body) in enumerate(subject_probes):
        append(client, 'INBOX', subject, identifier, index + 30, body=body)
    append(client, 'INBOX', 'eBay notice', 'subject-duplicate', 35, body='A duplicate subject header probe.', extra_subject='Order reference')
    append(client, 'Archive', 'Order confirmed', 'sender-archive', 36, body='A sender-only search probe.', sender='eBay <orders@ebay.com>')
    append(client, 'INBOX', 'Order received', 'sender-inbox', 37, body='A sender-only search probe.', sender='eBay <orders@ebay.com>')

    status, response = client.create(mailbox(MALICIOUS_FOLDER))
    if status != 'OK':
        raise RuntimeError(f'Could not create security folder: {response!r}')
    status, response = client.subscribe(mailbox(MALICIOUS_FOLDER))
    if status != 'OK':
        raise RuntimeError(f'Could not subscribe to security folder: {response!r}')
    append(client, MALICIOUS_FOLDER, 'folderprobe', 'folder-security', body='A disposable folder-name security probe.')
    feature_date = datetime.datetime.now(datetime.timezone.utc).replace(hour=12, minute=0, second=0, microsecond=0) - datetime.timedelta(days=3)
    append(client, 'INBOX', 'Feature attachment', 'feature-attachment', body='A disposable attachment probe.', attachment=True, date=feature_date)
    append(client, 'INBOX', 'Feature plain', 'feature-plain', body='A disposable plain-message probe.', date=feature_date + datetime.timedelta(days=1))
    for folder in ['INBOX', 'Archive', 'Trash', 'Junk', 'Spam']:
        append(client, folder, 'Scope probe', 'scope-' + folder.lower(), body='A disposable folder scope probe.', date=feature_date)
    print('Seeded 26 search messages, 3 native-action messages, 8 subject/sender probes, 2 feature probes, 5 scope probes and the folder-name probe.')


def inspect(client):
    result = {}
    for folder in [*FOLDERS, MALICIOUS_FOLDER]:
        status, _ = client.select(mailbox(folder), readonly=True)
        if status != 'OK':
            raise RuntimeError(f'Could not select {folder!r}')
        status, data = client.uid('search', None, 'ALL')
        if status != 'OK':
            raise RuntimeError(f'Could not search {folder!r}: {data!r}')
        messages = []
        for uid in data[0].split():
            status, parts = client.uid('fetch', uid, '(FLAGS BODY.PEEK[HEADER.FIELDS (SUBJECT FROM MESSAGE-ID)])')
            if status != 'OK':
                raise RuntimeError(f'Could not fetch {folder!r} UID {uid!r}: {parts!r}')
            headers = b''
            metadata = b''
            for part in parts:
                if isinstance(part, tuple):
                    metadata += part[0]
                    headers += part[1]
            parsed = email.parser.BytesParser(policy=email.policy.default).parsebytes(headers)
            flags = re.search(rb'FLAGS \(([^)]*)\)', metadata, re.IGNORECASE)
            messages.append({
                'uid': uid.decode(),
                'subject': str(parsed.get('Subject', '')),
                'from': str(parsed.get('From', '')),
                'messageId': str(parsed.get('Message-ID', '')),
                'flags': flags.group(1).decode().split() if flags else [],
            })
        result[folder] = messages
    print(json.dumps(result, sort_keys=True))


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('command', choices=['seed', 'inspect'])
    parser.add_argument('--port', type=int, required=True)
    args = parser.parse_args()
    client = connect(args.port)
    try:
        if args.command == 'seed':
            seed(client)
        else:
            inspect(client)
    finally:
        client.logout()


if __name__ == '__main__':
    main()
