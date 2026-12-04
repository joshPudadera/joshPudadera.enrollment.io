"""
generate_pdf.py
===============
Builds a styled PDF admission summary from pre_registrations data.

Usage:
    python generate_pdf.py <payload_json_path> <output_pdf_path>

Requires: pip install reportlab
"""

import sys
import json
import os

try:
    from reportlab.lib.pagesizes import A4
    from reportlab.lib import colors
    from reportlab.lib.styles import getSampleStyleSheet, ParagraphStyle
    from reportlab.lib.units import cm, mm
    from reportlab.lib.enums import TA_CENTER, TA_LEFT, TA_RIGHT
    from reportlab.platypus import (
        SimpleDocTemplate, Paragraph, Spacer, Table, TableStyle,
        HRFlowable, KeepTogether
    )
    from reportlab.platypus.flowables import HRFlowable
except ImportError:
    print("ERROR: reportlab not installed. Run: pip install reportlab", file=sys.stderr)
    sys.exit(1)


# ── Brand colours ─────────────────────────────────────────────
BRAND_DARK  = colors.HexColor('#1a3a8c')
BRAND_MID   = colors.HexColor('#2563eb')
BRAND_LIGHT = colors.HexColor('#eff6ff')
GREY_TEXT   = colors.HexColor('#555555')
GREY_LIGHT  = colors.HexColor('#888888')
WHITE       = colors.white
BLACK       = colors.HexColor('#1a1a2e')
RED         = colors.HexColor('#dc2626')
GREEN       = colors.HexColor('#16a34a')
AMBER       = colors.HexColor('#d97706')
ROW_ALT     = colors.HexColor('#f8fafc')


def v(data: dict, *keys) -> str:
    for k in keys:
        if isinstance(data, dict):
            data = data.get(k)
        else:
            return '—'
    return str(data).strip() if data else '—'


def status_color(status: str):
    s = (status or '').lower()
    if s in ('approved', 'enrolled'):
        return GREEN
    if s == 'rejected':
        return RED
    return AMBER


def doc_status_color(status: str):
    s = (status or '').lower()
    if s == 'approved': return GREEN
    if s == 'rejected': return RED
    return AMBER


def build(payload: dict, output_path: str):
    a    = payload.get('applicant', {})
    meta = payload

    doc = SimpleDocTemplate(
        output_path,
        pagesize=A4,
        topMargin=2*cm, bottomMargin=2.2*cm,
        leftMargin=2.2*cm, rightMargin=2.2*cm,
        title='BCP Admission Summary – ' + v(a, 'last_name') + ', ' + v(a, 'first_name'),
        author='BCP Enrollment Management System',
    )

    styles = getSampleStyleSheet()
    story  = []

    # ── Custom styles ─────────────────────────────────────────
    h1 = ParagraphStyle('H1', fontSize=15, fontName='Helvetica-Bold',
                        textColor=BRAND_DARK, alignment=TA_CENTER, spaceAfter=2)
    h2 = ParagraphStyle('H2', fontSize=10, fontName='Helvetica',
                        textColor=BRAND_MID, alignment=TA_CENTER, spaceAfter=2)
    meta_s = ParagraphStyle('Meta', fontSize=7.5, fontName='Helvetica',
                            textColor=GREY_LIGHT, alignment=TA_CENTER, spaceAfter=10)
    sec_s  = ParagraphStyle('Sec', fontSize=9.5, fontName='Helvetica-Bold',
                            textColor=BRAND_DARK, spaceBefore=10, spaceAfter=5)
    foot_s = ParagraphStyle('Foot', fontSize=7, fontName='Helvetica-Oblique',
                            textColor=GREY_LIGHT, alignment=TA_CENTER, spaceBefore=16)
    label_s = ParagraphStyle('Lbl', fontSize=8.5, fontName='Helvetica-Bold',
                             textColor=GREY_TEXT)
    value_s = ParagraphStyle('Val', fontSize=9, fontName='Helvetica', textColor=BLACK)
    empty_s = ParagraphStyle('Empty', fontSize=9, fontName='Helvetica-Oblique',
                             textColor=GREY_LIGHT)

    # ── Header block ──────────────────────────────────────────
    story.append(Paragraph('BESTLINK COLLEGE OF THE PHILIPPINES', h1))
    story.append(Paragraph('Office of the Registrar — Student Admission Summary', h2))
    story.append(Paragraph(
        f"Generated: {meta.get('generated_at','')} &nbsp;&nbsp;|&nbsp;&nbsp; By: {meta.get('generated_by','')}",
        meta_s
    ))
    story.append(HRFlowable(width='100%', thickness=1.5, color=BRAND_DARK, spaceAfter=8))

    # ── Status banner ─────────────────────────────────────────
    app_status = v(a, 'status')
    ref_num    = v(a, 'ref_number')
    full_name  = ' '.join(filter(lambda x: x and x != '—', [
        v(a,'first_name'), v(a,'middle_name'), v(a,'last_name')
    ]))
    if v(a,'suffix') != '—':
        full_name += ' ' + v(a,'suffix')

    banner_data = [[
        Paragraph(f'<font color="#1a3a8c"><b>{full_name}</b></font>', ParagraphStyle(
            'BN', fontSize=11, fontName='Helvetica-Bold', textColor=BRAND_DARK)),
        Paragraph(
            f'<font color="#888888">Ref No: </font><b>{ref_num}</b>',
            ParagraphStyle('BNR', fontSize=9, fontName='Helvetica', alignment=TA_RIGHT)
        ),
        Table([[Paragraph(app_status, ParagraphStyle(
            'STA', fontSize=9, fontName='Helvetica-Bold',
            textColor=status_color(app_status), alignment=TA_CENTER
        ))]],
            style=[
                ('BACKGROUND', (0,0), (-1,-1),
                 colors.HexColor('#dcfce7') if app_status.lower() in ('approved','enrolled')
                 else colors.HexColor('#fff7ed')),
                ('ROUNDEDCORNERS', [4,4,4,4]),
                ('BOX', (0,0), (-1,-1), 0.5,
                 GREEN if app_status.lower() in ('approved','enrolled') else AMBER),
                ('TOPPADDING', (0,0), (-1,-1), 4),
                ('BOTTOMPADDING', (0,0), (-1,-1), 4),
                ('LEFTPADDING', (0,0), (-1,-1), 10),
                ('RIGHTPADDING', (0,0), (-1,-1), 10),
            ],
            colWidths=[80]
        ),
    ]]
    banner = Table(banner_data, colWidths=[None, 110, 90])
    banner.setStyle(TableStyle([
        ('BACKGROUND', (0,0), (-1,-1), BRAND_LIGHT),
        ('BOX', (0,0), (-1,-1), 0.5, BRAND_MID),
        ('TOPPADDING', (0,0), (-1,-1), 10),
        ('BOTTOMPADDING', (0,0), (-1,-1), 10),
        ('LEFTPADDING', (0,0), (-1,-1), 12),
        ('RIGHTPADDING', (0,0), (-1,-1), 12),
        ('VALIGN', (0,0), (-1,-1), 'MIDDLE'),
    ]))
    story.append(banner)
    story.append(Spacer(1, 10))

    # ── Helper: two-column field table ────────────────────────
    def field_section(title: str, rows: list):
        story.append(Paragraph(f'▸  {title}', sec_s))
        tdata = []
        for label, value in rows:
            tdata.append([
                Paragraph(label, label_s),
                Paragraph(value if value and value != '—' else
                          '<font color="#aaaaaa">—</font>', value_s),
            ])
        t = Table(tdata, colWidths=[4.5*cm, None])
        t.setStyle(TableStyle([
            ('VALIGN',       (0,0), (-1,-1), 'TOP'),
            ('TOPPADDING',   (0,0), (-1,-1), 4),
            ('BOTTOMPADDING',(0,0), (-1,-1), 4),
            ('LEFTPADDING',  (0,0), (-1,-1), 6),
            ('RIGHTPADDING', (0,0), (-1,-1), 6),
            ('LINEBELOW',    (0,0), (-1,-1), 0.3, colors.HexColor('#e8edf4')),
            ('ROWBACKGROUNDS',(0,0),(-1,-1), [WHITE, ROW_ALT]),
        ]))
        story.append(KeepTogether([t, Spacer(1, 6)]))

    # ── 1. Applicant Identity ─────────────────────────────────
    field_section('Applicant Identity', [
        ('Reference No.',      v(a, 'ref_number')),
        ('Full Name',          full_name or '—'),
        ('Last Name',          v(a, 'last_name')),
        ('First Name',         v(a, 'first_name')),
        ('Middle Name',        v(a, 'middle_name')),
        ('Suffix',             v(a, 'suffix')),
        ('Applicant Type',     v(a, 'applicant_type')),
        ('Student Type',       v(a, 'student_type') if v(a,'student_type') else '—'),
        ('Application Status', v(a, 'status')),
        ('Date Submitted',     v(a, 'submitted_at')),
    ])

    # ── 2. Personal Details ───────────────────────────────────
    field_section('Personal Details', [
        ('Date of Birth',  v(a, 'birthday')),
        ('Sex',            v(a, 'sex')),
        ('Civil Status',   v(a, 'civil_status')),
        ('Nationality',    v(a, 'nationality')),
        ('Religion',       v(a, 'religion')),
        ('Place of Birth', v(a, 'place_of_birth')),
    ])

    # ── 3. Contact Information ────────────────────────────────
    field_section('Contact Information', [
        ('Email Address', v(a, 'email')),
        ('Mobile Number', v(a, 'phone')),
        ('Home Address',  v(a, 'address')),
    ])

    # ── 4. Academic Information ───────────────────────────────
    field_section('Academic Information', [
        ('Campus / Branch',       v(a, 'branch')),
        ('Course / Program',      v(a, 'course')),
        ('Year Level',            v(a, 'year_level')),
        ('Transfer Year Level',   v(a, 'transfer_year_level')),
        ('Previous School',       v(a, 'prev_school')),
        ('Prev. School Address',  v(a, 'prev_school_address') if v(a,'prev_school_address') else '—'),
        ('Year Graduated',        v(a, 'grad_year')),
        ('General Average',       v(a, 'general_average') if v(a,'general_average') else '—'),
        ('Honors / Awards',       v(a, 'honors') if v(a,'honors') else '—'),
    ])

    # ── 5. Family Information ─────────────────────────────────
    father_name = ' '.join(filter(lambda x: x and x != '—', [
        v(a,'father_first_name'), v(a,'father_middle_name'), v(a,'father_last_name')
    ])) or '—'
    mother_name = ' '.join(filter(lambda x: x and x != '—', [
        v(a,'mother_first_name'), v(a,'mother_middle_name'), v(a,'mother_last_name')
    ])) or '—'

    field_section('Family Information', [
        ('Father',              father_name),
        ("Father's Occupation", v(a, 'father_occupation') if v(a,'father_occupation') else '—'),
        ("Father's Phone",      v(a, 'father_phone') if v(a,'father_phone') else '—'),
        ('Mother',              mother_name),
        ("Mother's Occupation", v(a, 'mother_occupation') if v(a,'mother_occupation') else '—'),
        ("Mother's Phone",      v(a, 'mother_phone') if v(a,'mother_phone') else '—'),
        ('Guardian',            v(a, 'guardian_name') if v(a,'guardian_name') else '—'),
        ('Guardian Relation',   v(a, 'guardian_relation') if v(a,'guardian_relation') else '—'),
        ('Guardian Phone',      v(a, 'guardian_phone') if v(a,'guardian_phone') else '—'),
    ])

    # ── 6. Emergency Contact ──────────────────────────────────
    field_section('Emergency Contact', [
        ('Contact Person', v(a, 'emergency_name')),
        ('Relationship',   v(a, 'emergency_relation')),
        ('Contact Number', v(a, 'emergency_phone')),
    ])

    # ── 7. Submitted Documents ────────────────────────────────
    story.append(Paragraph('▸  Submitted Documents', sec_s))
    docs_list = payload.get('documents', [])
    doc_type_labels = {
        'BirthCertificate':    'PSA Birth Certificate',
        'ReportCard':          'Report Card (Form 138)',
        'GoodMoral':           'Good Moral Certificate',
        'Form137':             'Form 137',
        'MedicalCert':         'Medical Certificate',
        'IDPhoto':             'ID Photo (2×2)',
        'TranscriptOfRecords': 'Transcript of Records',
        'NCEResult':           'NCE Result',
        'HonorableDismissal':  'Honorable Dismissal',
        'Other':               'Other Document',
    }
    if docs_list:
        hdr_style = ParagraphStyle('DH', fontSize=8.5, fontName='Helvetica-Bold',
                                   textColor=WHITE)
        cell_style = ParagraphStyle('DC', fontSize=8.5, fontName='Helvetica',
                                    textColor=BLACK)
        status_cell = lambda s: Paragraph(
            f'<font color="{"#16a34a" if s=="Approved" else "#dc2626" if s=="Rejected" else "#d97706"}"><b>{s}</b></font>',
            ParagraphStyle('DST', fontSize=8.5, fontName='Helvetica-Bold', alignment=TA_CENTER)
        )
        doc_rows = [[
            Paragraph('Document Type', hdr_style),
            Paragraph('File Name', hdr_style),
            Paragraph('Status', hdr_style),
            Paragraph('Uploaded', hdr_style),
        ]]
        for d in docs_list:
            dtype = d.get('document_type', '—')
            dlabel = doc_type_labels.get(dtype, dtype)
            upload_date = (d.get('uploaded_at') or '—')[:10]
            doc_rows.append([
                Paragraph(dlabel, cell_style),
                Paragraph(d.get('file_name', '—'), cell_style),
                status_cell(d.get('status', '—')),
                Paragraph(upload_date, cell_style),
            ])
        dt = Table(doc_rows, colWidths=[5*cm, None, 2.2*cm, 2.5*cm])
        dt.setStyle(TableStyle([
            ('BACKGROUND',   (0,0), (-1,0), BRAND_DARK),
            ('ROWBACKGROUNDS',(0,1),(-1,-1), [WHITE, ROW_ALT]),
            ('VALIGN',       (0,0), (-1,-1), 'MIDDLE'),
            ('TOPPADDING',   (0,0), (-1,-1), 5),
            ('BOTTOMPADDING',(0,0), (-1,-1), 5),
            ('LEFTPADDING',  (0,0), (-1,-1), 7),
            ('RIGHTPADDING', (0,0), (-1,-1), 7),
            ('GRID',         (0,0), (-1,-1), 0.3, colors.HexColor('#e8edf4')),
            ('ALIGN',        (2,0), (2,-1), 'CENTER'),
        ]))
        story.append(dt)
    else:
        story.append(Paragraph('No documents uploaded yet.', empty_s))

    story.append(Spacer(1, 20))
    story.append(HRFlowable(width='100%', thickness=0.5, color=GREY_LIGHT, spaceAfter=6))

    # ── Footer ────────────────────────────────────────────────
    story.append(Paragraph(
        'This document was system-generated by the BCP Enrollment Management System. '
        'All information was provided by the applicant during the online admission process.',
        foot_s
    ))

    # ── Build PDF ─────────────────────────────────────────────
    # Page number footer
    def add_page_number(canvas, doc):
        canvas.saveState()
        canvas.setFont('Helvetica', 7)
        canvas.setFillColor(GREY_LIGHT)
        w, h = A4
        canvas.drawCentredString(w / 2, 1.2*cm, f'Page {doc.page}  —  BCP Enrollment Management System')
        canvas.restoreState()

    doc.build(story, onFirstPage=add_page_number, onLaterPages=add_page_number)
    print(f'OK: {output_path}')


if __name__ == '__main__':
    if len(sys.argv) < 3:
        print('Usage: python generate_pdf.py <payload.json> <output.pdf>', file=sys.stderr)
        sys.exit(1)

    json_path   = sys.argv[1]
    output_path = sys.argv[2]

    if not os.path.exists(json_path):
        print(f'Payload not found: {json_path}', file=sys.stderr)
        sys.exit(1)

    with open(json_path, 'r', encoding='utf-8-sig') as f:
        payload = json.load(f)

    build(payload, output_path)
