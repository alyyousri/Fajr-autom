{
    'name': 'فواتير الضرائب المتعثرة',
    'version': '19.0.1.0.0',
    'category': 'Accounting',
    'summary': 'قائمة بفواتير الضرائب المصرية المتعثرة، وزر يعالجها دون تكرار إرسالها',
    'author': 'Fajr',
    'license': 'LGPL-3',
    'depends': ['account_edi', 'l10n_eg_edi_eta'],
    # بيانات XML فقط، دون ملفات بايثون، حتى تُستورد في Odoo Online.
    'data': ['data/fields.xml', 'data/actions.xml', 'views/views.xml'],
    'installable': True,
}
