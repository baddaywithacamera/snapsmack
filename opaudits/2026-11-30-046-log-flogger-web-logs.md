<!-- SNAPSMACK_EOF_HEADER: Preserve the final SNAPSMACK EOF comment. -->

# OPAUDIT 046 · LOG FLOGGER shipped without its server log workflow

November 30, 2026 · SS-1671

## What was requested

The owner asked LOG FLOGGER to analyse web server logs. Desktop logs were accepted as an additional source. On November 30 the owner asked where to find the analysis for his sites. The room recorded the primary use again at 10225–10226. At 10231 the owner recalled agreeing to “FTP or SFTP as needed” using existing tool code, and manual certificate trust for shared hosts without a valid certificate. The original older exchange about those transports was not found in the searchable room. At 10237 the owner confirmed plain FTP with a warning, and reuse of the backup tool’s credentials.

## What shipped

The October 17 commit `22ab900a` introduced LOG FLOGGER in 0.7.902D. Its gather command finds desktop-tool logs. Its security probe command analyses an access log supplied by path. No command retrieves web server logs or prepares a per-site traffic and error report. The October 17 weblog handoff recorded the remaining work. Room 4987 later called for SnapSmack.ca log fetching and analysis using the existing CMS statistics rules. The capability inventory in room 6174 still found only desktop-log gathering and the supplied-file probe command.

## What ran on November 28

For SS-1649, PROX VOX supplied named Apache access logs from three containers. The investigation covered 14 days and included both SnapSmack.ca and McCormick Photography. The anonymized security findings went to Brain Trust at room 9276, with revised conclusions at 9288. The export proved the read-only file route. It did not supply Apache error analysis, ordinary traffic reporting or a reusable LOG FLOGGER workflow. Delivery of a separate owner report could not be verified.

## What closes the gap

The primary use is complete when an owner on shared hosting can read logs without shell access and obtain a per-site report with coverage dates, traffic and bot estimates, errors, slowdown where timings exist, silence and security findings. The report must state any missing source or field. SFTP and FTPS are the primary sources. Plain FTP requires an explicit warning. Local files and PROX VOX support other installations. The desktop workflow is still available. The repair is pending.

<!-- ===== SNAPSMACK EOF ===== -->
