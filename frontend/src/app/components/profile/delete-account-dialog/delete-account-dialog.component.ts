import { Component, DestroyRef, OnInit, inject } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { MatDialogRef } from '@angular/material/dialog';
import { Router } from '@angular/router';

import {
  AccountDeletionDecision,
  DeletionPreviewTrip,
} from '../../../interfaces/response.interface';
import { DialogService } from '../../../services/dialog.service';
import { UserService } from '../../../services/user.service';
import { mensajeHttp } from '../../../utils/error-mensaje';

// Decisión pendiente por cada viaje donde el usuario es el último admin.
interface DecisionPorViaje {
  viaje: DeletionPreviewTrip;
  accion: 'transfer' | 'delete';
  sucesorId: number | null;
  confirmaBorrado: boolean;
}

interface ErrorHttp {
  status?: number;
  error?: { message?: string; data?: unknown };
}

@Component({
  selector: 'app-delete-account-dialog',
  standalone: true,
  imports: [FormsModule],
  templateUrl: './delete-account-dialog.component.html',
})
export class DeleteAccountDialogComponent implements OnInit {
  cargando = true;
  errorCarga: string | null = null;
  decisiones: DecisionPorViaje[] = [];
  contrasenaActual = '';
  confirmaCuenta = false;
  borrando = false;

  private destroyRef = inject(DestroyRef);

  constructor(
    private dialogRef: MatDialogRef<DeleteAccountDialogComponent>,
    private userService: UserService,
    private dialogService: DialogService,
    private router: Router
  ) {}

  ngOnInit(): void {
    this.cargarVistaPrevia();
  }

  cargarVistaPrevia(): void {
    this.cargando = true;
    this.errorCarga = null;
    this.userService
      .deletionPreview()
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: (respuesta) => {
          this.cargando = false;
          this.decisiones = (respuesta.data?.trips ?? []).map((viaje) => ({
            viaje,
            accion: 'transfer',
            sucesorId: null,
            confirmaBorrado: false,
          }));
        },
        error: (err: ErrorHttp) => {
          this.cargando = false;
          this.errorCarga = mensajeHttp(err, 'No se pudo cargar tus viajes');
        },
      });
  }

  decisionesValidas(): boolean {
    return this.decisiones.every(
      (d) =>
        (d.accion === 'transfer' && d.sucesorId !== null) ||
        (d.accion === 'delete' && d.confirmaBorrado)
    );
  }

  puedeConfirmar(): boolean {
    return (
      !this.cargando &&
      !this.borrando &&
      this.contrasenaActual.length > 0 &&
      this.confirmaCuenta &&
      this.decisionesValidas()
    );
  }

  cancelar(): void {
    this.dialogRef.close({ success: false });
  }

  confirmar(): void {
    if (!this.puedeConfirmar()) {
      return;
    }
    this.borrando = true;
    const decisiones: AccountDeletionDecision[] = this.decisiones.map((d) =>
      d.accion === 'transfer'
        ? {
            trip_id: d.viaje.id,
            action: 'transfer' as const,
            new_admin_user_id: Number(d.sucesorId),
          }
        : { trip_id: d.viaje.id, action: 'delete' as const, confirm: true }
    );
    this.userService
      .deleteAccount(this.contrasenaActual, decisiones)
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: (respuesta) => {
          this.borrando = false;
          if (respuesta.success) {
            this.dialogRef.close({ success: true });
            localStorage.removeItem('authToken');
            this.dialogService.success('Tu cuenta se ha borrado');
            this.router.navigate(['/auth/login']);
          } else {
            this.dialogService.error(
              respuesta.message || 'No se pudo borrar tu cuenta'
            );
          }
        },
        error: (err: ErrorHttp) => {
          this.borrando = false;
          this.dialogService.error(this.mensajeFallo(err));
        },
      });
  }

  private mensajeFallo(err: ErrorHttp): string {
    const datos = err?.error?.data;
    if (
      datos !== null &&
      typeof datos === 'object' &&
      'must_set_password' in datos
    ) {
      return 'Esta cuenta aún no tiene contraseña propia. Fija una contraseña primero y vuelve a intentarlo.';
    }
    return mensajeHttp(err, 'No se pudo borrar tu cuenta');
  }
}
