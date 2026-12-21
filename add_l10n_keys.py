#!/usr/bin/env python3
import json
import os

# Keys to add to en.json
en_keys = [
    "Add description",
    "Edit description", 
    "Description saved",
    "Markdown is supported. Ctrl+Enter saves.",
    "The number shown in the linked app.",
    "Use the number shown in the linked app.",
    "Item type",
    "Item ID"
]

# Load en.json
with open('l10n/en.json', 'r', encoding='utf-8') as f:
    en_data = json.load(f)
en_translations = en_data['translations']

# Add keys to en.json
for key in en_keys:
    if key not in en_translations:
        en_translations[key] = key  # English value as placeholder
        print(f"Added en key: {key}")

# Add keys to all locale files
locale_files = [
    'da.json', 'de.json', 'es.json', 'fr.json', 'it.json', 'nb.json', 'nl.json',
    'pl.json', 'pt.json', 'pt_BR.json', 'ru.json', 'sv.json', 'tr.json', 'zh_CN.json', 'zh_TW.json'
]

for locale_file in locale_files:
    path = os.path.join('l10n', locale_file)
    with open(path, 'r', encoding='utf-8') as f:
        locale_data = json.load(f)
    
    translations = locale_data['translations']
    for key in en_keys:
        if key not in translations:
            # Use English as placeholder translation for now
            translations[key] = key
            print(f"Added {key} to {locale_file}")

# Save files
with open('l10n/en.json', 'w', encoding='utf-8') as f:
    json.dump(en_data, f, ensure_ascii=False, indent=2)
    
print("l10n keys added successfully")