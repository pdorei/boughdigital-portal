# Portal 2027: load test

Run on 26 December 2026 on one computer (10 processors, 32 GB), not on a server. Everything ran as it would on a server: Nginx, PHP-FPM with the settings from `deploy/`, PostgreSQL with row-level security, Redis, Horizon, Reverb and the collaboration server. A local program answered in place of Claude after 1.5 seconds. All data was invented.

**Result: 4 processors and 8 GB are enough for 50 people at once.** There was no error at any level. A server’s processors are slower than this computer’s, so repeat the test on staging.

## Figures

People opened pages, saved, uploaded, downloaded and typed together, with 1 to 3 seconds between steps. Each level ran for 20 seconds.

| People | Requests a second | Average | 95% faster than | 99% faster than | Errors | Processors used |
|---|---|---|---|---|---|---|
| 5 | 5.1 | 62 ms | 111 ms | 134 ms | 0 | 0.17 |
| 10 | 9.9 | 55 ms | 107 ms | 149 ms | 0 | 0.24 |
| 25 | 25.8 | 42 ms | 74 ms | 111 ms | 0 | 0.46 |
| 50 | 50.3 | 45 ms | 113 ms | 140 ms | 0 | 0.88 |
| 50 without any pause | 220.8 | 191 ms | 358 ms | 556 ms | 0 | 3.96 |

The last line is far more than 50 people can cause. It shows the limit: all 30 PHP processes were busy.

| People | Memory of PHP | Database connections | Live connections | Typing reaches the other person (95%) | Background job, average / longest |
|---|---|---|---|---|---|
| 5 | 581 MB | 2 | 7 | 28 ms | 2.2 / 2.4 s |
| 10 | 603 MB | 2 | 12 | 5 ms | 2.0 / 2.2 s |
| 25 | 623 MB | 3 | 29 | 2 ms | 2.5 / 3.7 s |
| 50 | 631 MB | 3 | 60 | 2 ms | 5.3 / 8.5 s |
| 50 without any pause | 1,715 MB | 32 | 60 | 16 ms | 2.1 / 2.9 s |

Job times include the 1.5 seconds of the stand-in for Claude. With 50 people, jobs waited because only 2 workers for Claude ran here; production has 3.

Highest memory of the other parts: Horizon with its workers 894 MB, PostgreSQL 482 MB, collaboration 129 MB, Reverb 66 MB, Nginx 46 MB, Redis 7 MB. **Together with PHP about 3.3 GB.**

## What was improved

| Problem | Before | Now |
|---|---|---|
| The task list asked for the same rights again for each row | 227 ms | about 64 ms |
| Waiting jobs were picked up slowly | about 4 s | about 2 s |

Rights are remembered only within one reading request. Saving always checks again.

## Limits of this test

- 20 seconds a level shows speed, not memory growth over days. Let staging run for a week.
- The testing program ran on the same computer.
- Real Claude answers take longer. That fills the queue, not the pages.
- Internet delay, HTTPS and S3 are not included.
