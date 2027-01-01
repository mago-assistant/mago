# Mago Assistant — Skills & Example Prompts

Overview of all available skills and example prompts to get the most out of the assistant.

## Configuration

### config_reader (read-only)
Read store configuration values by path.

```
What is my store name?
Show me the base URL
What is the default currency?
What locale is configured?
Show the value of web/secure/base_url
```

### config_writer (requires confirmation)
Modify store configuration values. Shows what will change before executing.

```
Change my store name to "My New Store"
Set the default currency to EUR
Set the store phone number to +31 20 123 4567
Show prices including tax in the catalog
Disable the welcome message
```

### cache_manager (requires confirmation)
Manage Magento caches — flush all, flush specific types, or check status.

```
Flush all caches
Flush the config cache
Flush full_page cache
Show cache status
Which caches are enabled?
```

### indexer_manager (requires confirmation)
Manage indexers — reindex, check status, or change mode.

```
Show indexer status
Reindex the product prices
Reindex everything
Set all indexers to schedule mode
Which indexers need reindexing?
```

---

## Analytics

### sales_data (read-only)
Query orders, revenue, top products, and customer order history.

```
What was my revenue this month?
Show revenue for last week
What are my top 10 selling products?
Show recent orders
How many orders did I get today?
Look up order #100000042
Search orders for customer john@example.com
Which products get refunded the most?
Show orders above 500 euro from last month
```

### product_data (read-only)
Search products, check stock, get product details, check how well attributes are filled, and find products without images.

```
How many products do I have?
Search for products with "jacket" in the name
Show me the product with SKU ABC-123
Which products are low on stock?
Show products under 10 stock
Find all disabled products
Which attributes are populated for the least number of SKUs?
How complete are the attributes of the Bag attribute set, including Magento's own attributes?
Which products have no image?
Which configurable products are missing a base image in the nl store view?
Which products have no small image for the category listings?
```

### category_data (read-only)
Enabled categories that show no products on the storefront, and products that no enabled category leads to, per store view.

```
Do I have any live categories with 0 live products in?
Which categories are empty in the nl store view?
How many products have no categories assigned?
Which products are only in disabled categories?
```

### product_management (requires confirmation)
Create a product or make up to ten copies of an existing product at once. Copies keep the original
images, descriptions, categories, websites, custom options and product links. They start disabled
unless you ask to enable them. Magento generates a SKU and URL key for each one you leave out.

```
Make a copy of WJ10 and leave it disabled.
Copy WJ10 twice. Make WJ10-BLUE blue at 49.95 and WJ10-RED red at 54.95.
Duplicate WJ10 as WJ10-SUMMER, name it Summer Jacket and use summer-jacket as the URL key.
```

### product_links (read / write)
Related, up-sell and cross-sell products. Writes show every link they change on the confirmation card first.

```
Which related products does WJ10 have?
Add 24-MB01 and 24-MB04 as cross-sells to all jackets in the Women category
Relate these three products to each other: WJ10, WJ11, WJ12
Remove all up-sells from the discontinued products
Show 24-MB04 first in the related products of WJ10
```

### stock_level / stock_level_msi (read-only)
Stock of up to 50 products by SKU in one call. Only one of the two is offered: `stock_level` reads the catalog stock item on stores without Multi-Source Inventory, `stock_level_msi` shows quantity per source and salable quantity per stock when MSI is enabled.

```
How much stock does SKU 24-MB01 have?
What is the stock of 24-MB01, 24-MB04 and 24-MB05?
Is SKU 24-MB01 in stock, and are backorders allowed?
Why is the salable quantity of SKU 24-MB01 lower than its stock?
```

### dead_stock (read-only)
Obsolete and slow-moving inventory, with a link to download the full list as CSV. Only products created before the period count, because Magento keeps no receipt date.

```
Which products have not sold in the last 6 months? I want a CSV.
Show slow-moving inventory over the last 12 months with more than a year of stock.
What is the stock value of our obsolete inventory?
```

### currency_rates (read-only)
The store's currency rates next to the European Central Bank reference rates, with the ones that deviate or are missing first.

```
Are our currency rates still up to date?
Compare our exchange rates with the ECB and flag anything more than 2% off.
```

### customer_data (read-only)
Customer counts, recent signups, top spenders, and lookups.

```
How many customers do I have?
Show recent signups from this week
Who are my top 10 spenders?
Look up customer john@example.com
How many customers signed up this month?
```

---

## Content

### content_generator (requires confirmation)
Generate product descriptions and meta tags using AI. Reviews content before saving.

```
Generate a product description for SKU ABC-123
Write meta tags for SKU JACKET-BLK
Generate a short description for SKU SHOE-42 in a casual tone
Rewrite the description for SKU ABC-123, make it more persuasive
Generate meta tags for SKU ABC-123 with keywords "summer" and "sale"
```

### cms_data (requires confirmation for updates)
Manage CMS pages and blocks — list, view, and update content.

```
List all CMS pages
Show me the homepage content
Show CMS block "footer_links"
List all CMS blocks
Update the "about us" page content
```

---

## Navigation

### admin_navigator (read-only)
Find direct links to admin pages, orders, products, and customers.

```
Where do I find the shipping settings?
Link to the tax configuration
How do I get to the catalog price rules?
Show me the link to order #100000042
Where is the email templates page?
```

---

## Combined Prompts

The assistant can combine multiple skills in a single request:

```
Change my store name to "New Store" and flush the config cache
What was my revenue this month and who are my top 5 customers?
Show me SKU ABC-123 and generate new meta tags for it
Reindex everything and flush all caches
How many orders did I get today and what's my revenue?
```

---

## Write Actions & Confirmation

Skills marked **requires confirmation** will show exactly what will happen before executing.
You'll see the tool name, parameters, and values — then choose **Confirm** or **Reject**.

Read-only skills execute automatically without confirmation.
