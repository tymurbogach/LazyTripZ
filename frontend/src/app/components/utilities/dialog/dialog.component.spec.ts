import { TestBed } from '@angular/core/testing';
import { MAT_DIALOG_DATA, MatDialogRef } from '@angular/material/dialog';
import { NoopAnimationsModule } from '@angular/platform-browser/animations';

import { DialogComponent } from './dialog.component';

describe('DialogComponent credential flows', () => {
  async function crear(data: Record<string, unknown>): Promise<{
    fixture: import('@angular/core/testing').ComponentFixture<DialogComponent>;
    cerrar: jasmine.Spy;
  }> {
    const cerrar = jasmine.createSpy('close');
    await TestBed.configureTestingModule({
      imports: [DialogComponent, NoopAnimationsModule],
      providers: [
        { provide: MatDialogRef, useValue: { close: cerrar } },
        { provide: MAT_DIALOG_DATA, useValue: data },
      ],
    }).compileComponents();
    const fixture = TestBed.createComponent(DialogComponent);
    fixture.detectChanges();
    return { fixture, cerrar };
  }

  function etiquetas(fixture: import('@angular/core/testing').ComponentFixture<DialogComponent>): string[] {
    const raiz = fixture.nativeElement as HTMLElement;
    return Array.from(raiz.querySelectorAll('mat-label')).map((e) => e.textContent?.trim() ?? '');
  }

  it('pide la contraseña actual al cambiar la contraseña', async () => {
    const { fixture } = await crear({
      icon: 'x',
      message: 'cambia tu contraseña',
      setPassword: true,
      requireCurrentPassword: true,
    });

    expect(etiquetas(fixture)).toContain('Contraseña actual');
  });

  it('omite la contraseña actual para cuentas por fijar', async () => {
    const { fixture } = await crear({
      icon: 'x',
      message: 'fija tu contraseña',
      setPassword: true,
      requireCurrentPassword: false,
    });

    expect(etiquetas(fixture)).not.toContain('Contraseña actual');
  });

  it('pide la contraseña actual al cambiar el email', async () => {
    const { fixture } = await crear({
      icon: 'x',
      message: 'cambia tu email',
      setEmail: true,
      requireCurrentPassword: true,
    });

    expect(etiquetas(fixture)).toContain('Contraseña actual');
    expect(etiquetas(fixture)).toContain('Nuevo email');
  });

  it('envía la contraseña actual al confirmar', async () => {
    const { fixture, cerrar } = await crear({
      icon: 'x',
      message: 'cambia tu contraseña',
      setPassword: true,
      requireCurrentPassword: true,
    });

    fixture.componentInstance.currentPassword = 'actual-secreta-1';
    fixture.componentInstance.password = 'nueva-secreta-2';
    fixture.componentInstance.confirmPassword = 'nueva-secreta-2';
    fixture.componentInstance.onConfirm();

    expect(cerrar).toHaveBeenCalledWith({
      success: true,
      data: jasmine.objectContaining({ currentPassword: 'actual-secreta-1' }),
    });
  });
});
