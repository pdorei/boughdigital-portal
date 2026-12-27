# File storage

New files go to the server's private folder or to one S3-compatible bucket. Choose under **Admin → Settings → File Storage**. The keys are stored encrypted and never shown again.

## Where files are

| File | Place | Who can open it |
|---|---|---|
| Client documents | `workspaces/{id}/clients/{id}/documents/` | People with access to the client. Clients see only documents that were shared with them |
| Writer invoices, attachments | `workspaces/{id}/…` | People with the matching permission |
| Workspace logo | `workspaces/{id}/logo/` | Anyone with the link |

Every file record keeps the disk it was stored on, so older files still open after a change.

## How a file leaves

A download always starts at the portal, which checks access. From the server the portal then sends the file itself. From S3 it sends the person to a link that works for 5 minutes. The address of the file is never in a page.

Logos in a private bucket get a link that lasts about a day.

## Upload rules

- Up to 20 MB for each document.
- PDF, Word, Excel, CSV, PowerPoint, text, PNG, JPG and WebP. Both the content and the file name are checked.
- Names on the disk are random. The original name is used only for the download.
- Deleting a document deletes its file.
- Files are not scanned for viruses.

The server's limits must be higher than 20 MB: `upload_max_filesize` and `post_max_size` in PHP, `client_max_body_size` in Nginx.

## Set up S3

1. Create a bucket. **Block all public access.** Switch on encryption and versioning.
2. Create a user for the portal with only this policy:

   ```json
   {
     "Version": "2012-10-17",
     "Statement": [
       { "Effect": "Allow", "Action": ["s3:GetObject", "s3:PutObject", "s3:DeleteObject"], "Resource": "arn:aws:s3:::BUCKET/*" },
       { "Effect": "Allow", "Action": "s3:ListBucket", "Resource": "arn:aws:s3:::BUCKET" }
     ]
   }
   ```

3. Enter key, secret, region and bucket under **Admin → Settings**. For another provider also enter its endpoint, and switch on path-style addresses if it asks for them.
4. **Leave the public URL empty.** It is only for a bucket that is meant to be public.
5. Choose **Test Connection**. It writes, reads and deletes a small file, and warns if anyone could read it.

`AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_DEFAULT_REGION`, `AWS_BUCKET` and `AWS_ENDPOINT` in `.env` are used when the settings page is empty.

## Existing files

Changing the storage does not move anything. Existing files stay on the server and keep working. Moving them needs a backup, the bucket and your approval, and no command for it exists yet. `workspaces:migrate-storage` is for something else: it moves files out of the old folders named after a workspace.

## Tests

| Check | Result |
|---|---|
| Upload rules, private download, other workspace, other client, signed out | PASS, automated and in the browser |
| S3 links, settings and the warning about a public bucket | PASS, with a stand-in for S3 |
| A real S3 or MinIO bucket | **NOT RUN** |
