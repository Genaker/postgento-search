# PostGento search (`Genaker_PgSearch`)

Part of [PostGento](https://github.com/Genaker/postgento), Magento on PostgreSQL.

Catalog search, category pages and layered navigation in PostgreSQL, without OpenSearch. Magento builds its documents
and requests as it does for OpenSearch; this module stores the documents in Postgres tables and translates the requests
to SQL.

The module has three parts, and each is switched on by itself:

| Part | Setting | Needs the PostgreSQL search engine |
|---|---|---|
| Search in PostgreSQL | `catalog/search/engine` = `postgres` | |
| [Ranking by ParadeDB](#paradedb-better-ranking-and-typos): the article number, the name and the other texts ranked apart, typos forgiven | `postgres_ranking`, `postgres_typos` | Found by itself in a search database of its own |
| [Search by meaning](#search-by-meaning-vectors-off-by-default) | `vector_enabled` | Yes |
| [Vectors of products](#vectors-for-other-modules-recommendations-a-chat-rag) for other modules, and [generated related, up-sell and cross-sell products](#related-up-sell-and-cross-sell-products-off-by-default) | `vector_products`, `links_enabled` | No, search can stay in OpenSearch |

## Installation

You need PostgreSQL 17 or later for the best ranking. Both extensions are optional:

| Extension | What it gives | Without it |
|---|---|---|
| `pg_textsearch` | BM25 ranking, as in OpenSearch | The full-text search built into Postgres ranks results |
| `vector` (pgvector) | Search by meaning | Search by words only |

The examples are for PostgreSQL 18; change the number for another version. "The search database" is the shop's own
database unless search has [a separate one](#a-separate-database-for-search).

### 1. pg_textsearch: search by words with BM25

Ready packages for Linux (amd64 and arm64) are on its [Releases page](https://github.com/timescale/pg_textsearch/releases).
To build it from source on Linux or macOS:

    # Debian and Ubuntu only: compiler and Postgres headers
    sudo apt install build-essential git postgresql-server-dev-18

    git clone https://github.com/timescale/pg_textsearch
    cd pg_textsearch
    make
    sudo make install

If there are several Postgres versions on the machine, add `PG_CONFIG=/path/to/pg_config` to both `make` commands.

Add it to `postgresql.conf`, after a comma if the list already has something, and restart Postgres:

    shared_preload_libraries = 'pg_textsearch'

Then, in the search database, as a superuser:

    CREATE EXTENSION pg_textsearch;

### 2. pgvector: search by meaning

Skip this step if you do not need search by meaning. Pick one way:

    # Debian and Ubuntu, with the PostgreSQL APT repository
    sudo apt install postgresql-18-pgvector

    # RHEL, Rocky and Alma, with the PostgreSQL Yum repository
    sudo dnf install pgvector_18

    # From source, Linux or macOS
    git clone --branch v0.8.1 https://github.com/pgvector/pgvector.git
    cd pgvector
    make
    sudo make install

No restart is needed. In the search database, as a superuser:

    CREATE EXTENSION vector;

Check both:

    SELECT extname, extversion FROM pg_extension WHERE extname IN ('pg_textsearch', 'vector');

### 3. The module

`composer install` in PostGento installs it. It does nothing until its engine is chosen:

    bin/magento config:set catalog/search/engine postgres
    bin/magento cache:clean config
    bin/magento indexer:reindex catalogsearch_fulltext

A new shop needs no search server at all: create the extensions in its empty database and run `bin/magento setup:install`
with `--search-engine=postgres` and no other search options. `Installer/` adds this name to the list of engines in PostGento; plain
Magento and Mage-OS refuse it, so there install with OpenSearch and switch the engine afterwards.

Reindex again if an extension is added later: the module looks for extensions only when it builds an index, never
during a search. `bin/magento config:set catalog/search/postgres_ranking builtin` keeps the built-in ranking even with
an extension; the [other values](#paradedb-better-ranking-and-typos) are `auto`, `textsearch` and `paradedb`.

## Switching off and removing

**Switch off, keep the data.** In the admin panel open Stores > Configuration > Catalog > Catalog > Catalog Search and
choose another Search Engine, then reindex. The same from the command line:

    bin/magento config:set catalog/search/engine opensearch
    bin/magento cache:clean config
    bin/magento indexer:reindex catalogsearch_fulltext

Magento's own code then does the searching and the indexing. Choose `PostgreSQL` and reindex to come back.

Vectors and generated links go on working with OpenSearch when they are switched on. To stop them too, set
`vector_products` and `links_enabled` to No. Links that were generated stay in the shop until
`bin/magento genaker:search:links --clear`.

**Remove.** The first command goes back to OpenSearch and deletes the search tables, the vectors, the generated links
and the settings. Links that people made stay.

    bin/magento genaker:search:remove
    bin/magento module:disable Genaker_PgSearch
    bin/magento setup:upgrade
    bin/magento indexer:reindex catalogsearch_fulltext

Do not leave the first command out if links were generated: `setup:upgrade` deletes the table that tells them from links
that people made, and then they stay for good.

After that `composer remove genaker/postgento-search` deletes its files.

OpenSearch has to run and its address has to be in the same place of the configuration. If the module is gone while the
setting still says `postgres`, the shop does not break: Magento takes OpenSearch and writes that to the log. It writes it
every time it asks for the engine, and a reindex asks for each product, so the log of a large shop grows by hundreds of
megabytes. Change the setting first.

## Best sellers higher in search results, off by default

In the admin panel: Stores > Configuration > Catalog > Catalog > Catalog Search > **Best Sellers Higher in Relevance**.
The same from the command line:

    bin/magento config:set catalog/search/postgres_best_sellers 1
    bin/magento cache:clean config

It changes only the order of search results that are sorted by Relevance. The same products are found, and other sort
orders and category pages stay as they are. Set it to 0 and the order is the old one at once.

- The words stay the main thing. The product with the most orders gets 50% of its relevance on top, the others less.
- Cron counts the orders of the last 90 days every hour, without the canceled ones. It counts orders, not pieces, so one
  customer who buys a thousand does not make a best seller. No reindex is needed.
- Orders of all store views are counted together.
- A search for an article number (one word with a digit) does not look at sales.

## The search box of the admin panel

The box above the grid of products searches in the same index, so it answers at once in a large shop. Magento itself reads
the names and descriptions of all products for that.

From the words to the first page of the grid, in a shop with 124,914 products:

| Words | Magento itself | Search index |
|---|---|---|
| jacket | 812 ms, 3,123 found | 13 ms, 3,123 found |
| solar jacket | 793 ms, 90 found | 2 ms, 90 found |
| blue hoodie | 765 ms, none found | 5 ms, 610 found |
| WJ01 | 741 ms, 90 found | 4 ms, 90 found |

- It finds products with all the words, in any order and in any attribute that is used in search. The last word may be only
  begun, and an exact article number is found right after the product is saved.
- It also finds what customers do not see: variants, products that are switched off or out of stock, and products with the
  visibility "Not Visible Individually" or "Catalog". The index keeps their words marked as hidden, so the shop never shows
  or counts them.
- When the index has nothing for the words, Magento searches itself as before. That finds a part from the middle of a word,
  and takes as long as before.
- It starts to work after the first full reindex of Catalog Search:
  `bin/magento indexer:reindex catalogsearch_fulltext`. Until then Magento searches itself.

To switch it off: Stores > Configuration > Catalog > Catalog > Catalog Search > **Use the Search Index in the Admin**, or
`bin/magento config:set catalog/search/postgres_admin_search 0`.

## Search by meaning (vectors), off by default

A search for "something to keep me warm outside" can find a fleece jacket that has none of these words. Results of the
search by words and by meaning are merged by their places in the two lists; filters, counts and prices work the same.

1. Install [pgvector](https://github.com/pgvector/pgvector), step 2 above.
2. Switch it on in Stores > Configuration > Catalog > Catalog > Catalog Search and give the key of the AI service in the
   group Product Vectors (AI) of the same page, or here:

       bin/magento config:set catalog/search/vector_enabled 1
       bin/magento config:set catalog/search/vector_api_key YOUR_KEY   # saved encrypted
       bin/magento cache:clean config

3. `bin/magento indexer:reindex catalogsearch_fulltext`
4. `bin/magento genaker:search:vectorize --limit=10` tries it on ten products; `--products=1,2,3` names them. Cron makes
   the rest, `vector_per_run` products every 5 minutes; set it to 0 to keep cron from spending tokens.

- Google Gemini and OpenAI are included. For another service implement
  `Genaker\PgSearch\Api\EmbeddingProviderInterface` and add the class to the `providers` of
  `Genaker\PgSearch\Model\Vector\ProviderPool` in `di.xml`.
- A vector belongs to the text of the product: a reindex or a new price sends nothing to the service again.
- What customers type is sent to the service too, once per text in 30 days (Magento's cache). Article numbers are not.
  Mention this in the privacy policy of the shop.
- The first search for a new text waits for the service. If it fails or takes over 3 seconds, words alone are searched.
- `vector_min_similarity` is 0.65 for Gemini, chosen on a handful of products, and 0.35 for OpenAI, which has not been
  tried yet. It depends on the model and the catalog, so check it on real searches.
- While only a part of the products has vectors, that part gets better places than it should.
- Settings given as `CONFIG__DEFAULT__...` environment variables need `E` in `variables_order` of php.ini.

### Size of vectors and what goes into them

All settings are in `catalog/search/` and in the admin panel under Product Vectors (AI). Clean the config cache after a
change.

| Setting | Default | What it does | After a change |
|---|---|---|---|
| `vector_text_length` | 1000 | Characters of the name and description that are sent; the rest is cut between words. 0 sends everything, and what is over the limit of the model is then cut or refused by the service | Reindex Catalog Search; only products whose text became different need new vectors |
| `vector_batch` | 50 | Products in one request, up to 100 | Nothing |
| `vector_dimensions` | 768 | Numbers in a vector | New vectors for all products |
| `vector_index` | `compact` | `compact` or `precise`, see below | `genaker:search:vectorize --limit=0` or the next cron run makes the new index from the vectors that are there |

A vector is in the table with 16 bits for each number (`halfvec`). The `precise` index has all of it once more. The
`compact` one has only one bit for each number: it finds four times more vectors than needed, and the full numbers from
the table then put them in order. Measured on 38,262 real vectors (articles from DBpedia, an OpenAI model, 768 numbers),
200 searches, everything in memory:

| | Table | Index | First 10 are right | First 100 are right | Search in the module |
|---|---|---|---|---|---|
| `precise` | 60 MB | 75 MB | 98.9% | 94.1% | 2.8 ms |
| `compact` | 60 MB | 15 MB | 99.6% | 90.7% | 6.8 ms |

- `precise` suits a small catalog, or one where links between products are generated often: 3.4 ms for a product instead
  of 10.6 ms.
- Fewer numbers save less than they lose: with 256 instead of 768 only 59% of the first 100 are right in the same test.
- `bin/magento genaker:search:vectorize --clean` deletes vectors that no product needs any more, for example after texts
  were changed. A product that is switched off at that moment needs a new vector when it comes back.

## Related, up-sell and cross-sell products, off by default

Chosen from the same vectors, offline. The AI service is asked only for the vectors of products that have none, never
to choose links.

| Kind | Which products | Number |
|---|---|---|
| Related | The closest in meaning in the same category | `links_related`, 8 |
| Up-sell | The same, but more expensive, up to twice the price | `links_upsell`, 4 |
| Cross-sell | The closest in other categories, not more expensive | `links_crosssell`, 4 |

"The same category" is the deepest category of the product. 0 switches a kind off.

    bin/magento config:set catalog/search/links_enabled 1
    bin/magento cache:clean config
    bin/magento indexer:reindex catalogsearch_fulltext          # texts for the vectors
    bin/magento genaker:search:vectorize --limit=1000           # vectors, if cron has not made them yet
    bin/magento indexer:reindex genaker_search_product_links    # the links

`bin/magento genaker:search:links --products=1,2` does it for some products, and `--clear` removes all generated links.
Cron generates the links again after it has made the last missing vectors.

- These are ordinary product links, so the product page, the cart, the API and the admin panel show them with no changes.
- Links that people made stay and come first; generated ones fill the places that are left. A generated link that is
  deleted by hand comes back at the next run.
- This works without the search by meaning and with any search engine: `vector_enabled` can stay 0, and Catalog Search can
  stay on OpenSearch.
- Up-sell and cross-sell depend on prices. With `indexer:set-mode schedule genaker_search_product_links` cron updates the
  links of a product after its price or category has changed; otherwise run the last command from time to time.
- For a configurable product the lowest price of its variants counts.
- 20,000 products took 78 seconds on a laptop.

## Vectors for other modules: recommendations, a chat, RAG

Vectors are useful without our search. With `vector_products` on, every product that can be found in the shop has a
vector in PostgreSQL that is kept up to date, whatever does the searching:

    bin/magento config:set catalog/search/vector_products 1
    bin/magento config:set catalog/search/vector_api_key YOUR_KEY
    bin/magento cache:clean config
    bin/magento indexer:reindex catalogsearch_fulltext

Another module asks for `Genaker\PgSearch\Api\SimilarProductsInterface` in its constructor:

    $this->similar->toText('what do I wear when it is cold outside?', $storeId, 5);   // [product id => similarity]
    $this->similar->toProduct($productId, $storeId, 5);                               // does not ask the AI service

For RAG, load the products by these ids and give their names and descriptions to the language model. Only products that
customers can see are returned. An error of the AI service comes to the caller as an exception.

With OpenSearch the module writes each product to PostgreSQL at the same time as Magento writes it to OpenSearch: its
text for the vector, filter values and price, without the indexes that the search needs. The database of the shop has to
be PostgreSQL, or there has to be a connection named `search` to one.

## A separate database for search

Search needs no setting to run in the shop's database. To take its load off that database, add connections to
`db/connection` in `app/etc/env.php`. Each has the same keys as `default`.

| Connection | What goes there |
|---|---|
| `default` only | Everything, as in a usual shop |
| `search` | The search tables, their indexing and all searches |
| `search_read`, `search_read_2`, ... | Searches only; these are replicas of `search` |

The search database can be [ParadeDB](#paradedb-better-ranking-and-typos), which ranks better and forgives typos.

- Create an empty database, and in it the `pg_textsearch` extension if BM25 is wanted, on the `search` server and
  preload the extension on every replica. Then clean the configuration cache and run
  `bin/magento indexer:reindex catalogsearch_fulltext`. The module creates its tables itself.
- Each page load picks one replica at random. If it cannot be reached, the next one answers, then `search`. When
  `search` is configured, searches never fall back to the shop's database.
- Give the connections to replicas a short connection timeout: a server that does not answer at all, unlike one that
  refuses the connection, holds the page until the timeout.
- Attribute settings are read from the shop's database, once in a reindex. Products are loaded from it too: the search
  returns only ids and counts.
- After the switch the old `pgsearch_*` tables in the shop's database are not used and can be dropped.

## ParadeDB: better ranking and typos

[ParadeDB](https://www.paradedb.com/) is PostgreSQL with the `pg_search` extension. When search has a database of its
own and that database is ParadeDB, the module finds it by itself and ranks with it:

| The search database has | Ranking | Typos |
|---|---|---|
| ParadeDB (`pg_search` 0.25.0 or later), and no `search_read` replicas | BM25 of the fields of each Search Weight on their own (in a new shop: the article number, the name, all the other texts): a word in the name is worth more than many in the description | "swetter" finds sweaters |
| `pg_textsearch` | BM25 over one text of a product | Not forgiven |
| Neither | The full-text search built into Postgres | Not forgiven |

The search engine of the shop stays "PostgreSQL", and everything else is the same code: the tables, the filters, the
layered navigation, the vectors and the best sellers.

**It works only in a search database of its own.** The database of the shop stays plain PostgreSQL: there ParadeDB is
never used, even when somebody has installed the extension.

**It costs nothing during a search.** The module asks the database what is installed only when it creates an index,
which is at installation and at a full reindex, and keeps the answer with the index. A search reads it from there with
the rest of the index's description, as it did before.

1. Start ParadeDB. Its image has the extension ready in the database it creates:

       docker run -d --name search -p 127.0.0.1:5433:5432 -v search:/var/lib/postgresql \
         -e POSTGRES_USER=magento -e POSTGRES_PASSWORD=secret -e POSTGRES_DB=search paradedb/paradedb:latest-pg18

   In a ParadeDB that is installed another way: `CREATE EXTENSION pg_search;` in the search database.
2. Add the connection `search` to `db/connection` in `app/etc/env.php`, with the same keys as `default`:

       'search' => [
           'host' => '127.0.0.1:5433',
           'dbname' => 'search',
           'username' => 'magento',
           'password' => 'secret',
           'model' => 'mysql4',
           'engine' => 'postgresql',
           'active' => '1',
       ],

3. Build the index:

       bin/magento indexer:reindex catalogsearch_fulltext

The choice can be made by hand in **Stores → Configuration → Catalog → Catalog Search → Ranking of Search Results**,
or with `bin/magento config:set catalog/search/postgres_ranking <value>`, and takes effect at the next reindex:

| Value | Ranking |
|---|---|
| `auto`, the default | The best that the search database has, in the order of the table above |
| `paradedb` | ParadeDB, also with `search_read` replicas. The reindex says what is missing when the connection `search` is not there, or the extension is not there or is older than 0.25.0 |
| `textsearch` | `pg_textsearch`, with an error when it is not installed |
| `builtin` | The search built into Postgres, whatever is installed |

An index keeps the ranking it was built with until it is rebuilt, so changing the setting or installing an extension
does nothing to a working shop before the reindex.

Typos:

- They are forgiven only when the search by words finds nothing, so a search that finds products is never widened.
- Only a word that, as it is typed, is in no product may have a typo. A word that the catalog knows is taken as it
  is: when "shirt" finds nothing because a filter leaves the shirts out, skirts are not shown instead.
- A search for all the words stays one: with `minimum_should_match` of 100%, every word has to be in the product,
  as it is typed or, for a word that no product has, with a typo. "blue jaket" finds blue jackets; "blue jacket"
  in a shop with blue rackets and red jackets finds nothing.
- A word of 4 to 8 letters may have one wrong, missing or extra letter, a longer word two. Shorter words, words with a
  digit (article numbers) and the empty words of the language ("with", "from") are taken as they are typed.
- The 100 best products are shown, and the filters, counts and pages work on them as on any search.
- `bin/magento config:set catalog/search/postgres_typos 0` switches them off; the setting is "Forgive Typos" in the admin
  panel.

What to know before using it:

- **Licence.** ParadeDB Community is under AGPL-3.0. This module has none of its code and only sends it SQL, but who
  changes ParadeDB, or gives copies of it to others, has to follow that licence. Its Enterprise edition is commercial.
- **Replicas.** By its documentation, ParadeDB Community does not copy its index to physical replicas, so with
  `search_read` connections the automatic choice leaves ParadeDB alone. ParadeDB Enterprise replicates the index:
  there set `postgres_ranking` to `paradedb`. We have not tried either.
- **Managed databases.** `pg_search` needs a server of your own or ParadeDB's cloud; we did not find it among the
  extensions of Amazon RDS.
- Tested with `pg_search` 0.25.3, 0.26.0 and 0.28.4 on PostgreSQL 18; the tests on GitHub run with 0.28.4. Versions before 0.25.0 have no index of the type that
  the module creates, and the automatic choice passes them by. `pg_textsearch` is not needed in that database.
- The stemming and the empty words follow the language of the store view for the languages that ParadeDB knows; for the
  others, words are compared as they are written.

## Speed next to OpenSearch

Both servers ran on one computer (6 cores, 16 GB) without Docker: PostgreSQL 18 and OpenSearch 2.19.1 with 1 GB of heap.
The store has 95,183 products. The requests are the ones that Magento sent for real pages, and each engine answered them
through its own client in Magento. Milliseconds for all search requests of a page, the median of 15:

| Page | PostgreSQL | OpenSearch |
|---|---|---|
| Category with 30,000 products | 31-32 | 26-32 |
| The same, sorted by name | 34 | 29 |
| The same, page 50 | 32 | 35 |
| The same, a price from 20 to 30 | 9 | 7 |
| The same, two filters, 175 products left | 3 | 5 |
| Search for one or two words | 4-5 | 6-8 |
| Search for five words | 8 | 7 |
| Search for an article number | 9 | 7 |
| All 16 pages together | 272 | 261 |

- Magento sends up to four requests for a page. OpenSearch does the work each time; here the first answer serves them all.
  The first request alone takes OpenSearch about half as long in a large category: 17-19 ms against 31.
- With 12 customers at once PostgreSQL answered 260 pages a second and OpenSearch 279, with the clients on the same
  computer.
- Totals and counts of filters were the same on all pages but one, where OpenSearch found 394 products and PostgreSQL 395.
  Of the 12 products on a page 11 or 12 were the same, except in the search for `24-MB01`: after that product come its own
  variants, while OpenSearch shows products that only have the number 24.
- Products of this store share 261 sets of filter values. In a store where nearly every product has a set of its own,
  large categories take longer; that has not been compared with OpenSearch.
- Names are sorted by the alphabet of the store's language. OpenSearch sorts them by bytes, so in Ukrainian "є", "і" and
  "ґ" come after "я".

## Tests

Unit tests need nothing:

    vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist vendor/genaker/postgento-search/Test/Unit

Integration tests need an empty Postgres database with both extensions, and no OpenSearch. In
`dev/tests/integration/etc/install-config-mysql.php` give `'db-engine' => 'postgresql'`, the address of that database and
`'search-engine' => 'postgres'`, without `opensearch-*` lines. Then:

    cd dev/tests/integration
    ../../../vendor/bin/phpunit ../../../vendor/genaker/postgento-search/Test/Integration

| Test | What it checks |
|---|---|
| `InstallTest` | Magento installs and works with this engine alone |
| `SearchEngineTest` | Requests as Magento sends them to OpenSearch: words, filters, order, pages, counts, a reindex during a search |
| `ParadeDbTest` | All of `SearchEngineTest` in a search database with ParadeDB, which the module finds by itself, then the ranking by fields, the typos (with filters, prices, pages, sorting, best sellers and search by meaning), other languages, replicas, the change from one ranking to another, and that a search does not ask what is installed. It needs a ParadeDB database: `PGSEARCH_PARADEDB_HOST=127.0.0.1:5433`, and `PGSEARCH_PARADEDB_NAME`, `_USER` and `_PASSWORD` when they are not `search`, `magento` and `magento`. Without it the test is skipped |
| `ParadeDbCatalogTest` | The same database through Magento itself: its indexer fills the search database, the search page finds products and forgives a typo, with its filters and in a shop that searches for all the words, the category page is sorted and paged |
| `RankingChoiceTest` | The ranking in a shop without a search database: what the automatic choice takes, what is refused, and that an index made by an earlier version goes on |
| `BatchTest` | A reindex by batches gives the same as Magento's own plugins |
| `CatalogTest` | Products, categories and layered navigation through Magento's own indexer and collections |
| `HiddenProductsTest` | The search box of the admin panel finds products that customers do not see, and pages, prices and counts of the shop do not have them |
| `BestSellersTest` | Sales in the relevance: on, off, which orders count, together with vectors |
| `VectorSearchTest` | Search by meaning: what is sent and what is not, both kinds of index, limits, a service that is down |
| `VectorCopyTest` | Vectors, links and the interface for other modules while OpenSearch does the searching |
| `AdminFormTest` | The settings page as an administrator sees it |
| `ProductLinksTest` | Generated links and the ones people made; removal of the module's data |

The AI service in them is a fake one, so they cost nothing. The tests of a real service are only on its request and
answer formats.

## Limits

- No synonyms or spelling suggestions. Typos are forgiven only with [ParadeDB](#paradedb-better-ranking-and-typos).
- `minimum_should_match` other than 100% means "any word".
- With `pg_textsearch`, BM25 ranks a product as one text, in which important fields are repeated. OpenSearch ranks each
  field apart, so the order of products with close scores can differ. ParadeDB ranks apart the fields of different
  Search Weights, and together those of the same weight.
- BM25 ranks the best 1000 documents of a request; the others follow them.
