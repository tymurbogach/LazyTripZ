import { Component, Inject } from '@angular/core';
import { MAT_DIALOG_DATA, MatDialogRef } from '@angular/material/dialog';
import { MatFormFieldModule } from '@angular/material/form-field';
import { MatInputModule } from '@angular/material/input';

import { FormsModule } from '@angular/forms';

// Datos que acepta el diálogo de credenciales. requireCurrentPassword vale
// true por defecto: solo se omite para cuentas que aún deben fijar contraseña.
export interface CredentialDialogData {
  icon: string;
  message: string;
  confirm?: boolean;
  setPassword?: boolean;
  setEmail?: boolean;
  requireCurrentPassword?: boolean;
}

@Component({
  selector: 'app-dialog',
  imports: [FormsModule, MatFormFieldModule, MatInputModule],
  templateUrl: './dialog.component.html',
  styleUrl: './dialog.component.css'
})
export class DialogComponent {
  password: string = '';
  confirmPassword: string = '';
  currentPassword: string = '';
  email: string = '';

  constructor(
    public dialogRef: MatDialogRef<DialogComponent>,
    @Inject(MAT_DIALOG_DATA) public data: CredentialDialogData,
  ) {}

  // La contraseña actual se pide, pero solo se envía si el campo existe.
  requiresCurrentPassword(): boolean {
    return (this.data.setPassword || this.data.setEmail) === true
      && this.data.requireCurrentPassword !== false;
  }

  onConfirm(): void {
    if (this.data.setEmail) {
      this.dialogRef.close({
        success: true,
        data: {
          email: this.email,
          currentPassword: this.currentPassword || undefined
        }
      });
      return;
    }
    this.dialogRef.close({
      success: true,
      data: this.data.setPassword
        ? {
            password: this.password,
            confirmation: this.confirmPassword,
            currentPassword: this.currentPassword || undefined
          }
        : (this.password ? this.password : null)
    });
  }

  onCancel(): void {
    this.dialogRef.close({
      success: false
    });
  }
}
