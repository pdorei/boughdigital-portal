# Website audits

A crawl is made with Screaming Frog on a computer and uploaded on the client page under **Website audit**. The portal does not crawl websites itself.

## The file

- In Screaming Frog open **Internal**, choose **All** and export as CSV. The columns may stand in any order, separated by a comma, semicolon or tab.
- At most 20 MB and 50,000 addresses. A file over a limit is refused. It is never read in part.
- `ReadSiteCrawl` reads the file line by line on the queue `reports`. Everything is stored or nothing, and the file is deleted afterwards.
- An address that is in the file twice counts once, with its first line.

## Who may do what

- See crawls, results and reports: `reporting.performance.view` and access to the client (Admins and Team Leaders by default).
- Upload and delete: `reporting.performance.update`.
- Create tasks: the normal permission to create tasks.
- Clients never see crawls. They see a report only after their Team Leader released it.

## Rules

A rule is only used when the file has its columns. Otherwise the result is "Not checked", never zero. Rules about titles, headings, descriptions, words, clicks, links and speed only look at HTML pages that answer with 200 and may be indexed.

| Problem | Importance | Columns | What to do |
| --- | --- | --- | --- |
| Pages with a server error (5xx) | High | status code | Find the cause in the server log and repair the page. |
| Pages that do not exist or refuse access (4xx) | High | status code | Restore the page, redirect it to the best match, or remove the links to it. |
| Pages without an answer | High | status code | Open the address by hand. Check blocking rules, timeouts and the certificate. |
| Pages without a title | High | title 1 | Write a title of 30 to 60 characters with the main keyword. |
| Pages Google may not index | Medium | status code, content type, indexability | Check that each one is meant to stay out. Remove the block where it is not. |
| Addresses that redirect (3xx) | Medium | status code | Change the links on the site to the final address. |
| Pages opened without https | Medium | address | Redirect http to https and change the links. |
| Pages that share a title | Medium | title 1 | Give each page its own title. |
| Pages without a main heading (H1) | Medium | h1-1 | Add one H1 that describes the page. |
| Pages without a meta description | Medium | meta description 1 | Write a description of up to 160 characters. |
| Pages with fewer than 300 words | Medium | word count | Add useful text, or join the page with a related one. |
| Pages with exactly the same content | Medium | hash | Keep one page and redirect the others or point their canonical to it. |
| Pages that take more than 1 second to answer | Medium | response time | Check hosting, caching and heavy plugins. |
| Pages no other page links to | Medium | inlinks | Link to them from related pages or the menu. |
| Titles longer than 60 characters | Low | title 1 | Shorten the title and keep the main keyword at the start. |
| Titles shorter than 30 characters | Low | title 1 | Add what makes the page useful, the place or the brand. |
| Pages that share a meta description | Low | meta description 1 | Write a description for each page. |
| Meta descriptions longer than 160 characters | Low | meta description 1 | Shorten the description. |
| Pages with more than one main heading (H1) | Low | h1-1, h1-2 | Keep one H1 and make the others H2. |
| Pages more than 3 clicks from the home page | Low | crawl depth | Link to important pages higher up on the site. |
| Images larger than 200 KB | Low | content type, size (bytes) | Make the images smaller and save them as WebP. |

The rules are in `App\Services\Audits\CrawlRules`. Change this table when a rule changes.

## Comparison

- With the crawl before it, address by address: solved, new, and addresses that were added or are gone. A rule that one of the two files could not answer is left out.
- With the newest crawl of each competitor, as a share of all addresses, because sites differ in size.

## Audit document

**Reports**, type **Technical SEO audit**, turns a crawl into a Word or PDF document. Every number is counted from the crawl. Speed for visitors, links from other sites and the quality of the text are not part of it, and the document says so.
