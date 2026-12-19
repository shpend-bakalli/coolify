---
type: fixed
---
Placed GitHub runners on a small server while a larger server had more free slots

- A new runner goes to the least full server (running runners divided by its parallel runners). When servers are equally full, the one with the most free slots is used, then the oldest configuration
